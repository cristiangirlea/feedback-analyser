# retrieval

A Composer package for Laravel 13 on PostgreSQL. It searches a table the host describes, only
inside a scope the host names, ranks the rows with a named and versioned ranking, and writes one
record per search. It also answers questions with checked citations.

Version 0.1.0 has four modes: keyword, vector, fused, and fused with rerank.

## What it does

- **A corpus contract.** The host describes one searchable set of rows: the table, the key
  column, the text column, the `tsvector` column and the columns a scope may use. The package
  never guesses a name, and every name is checked as a plain identifier before it reaches SQL.
- **A required scope.** Every search puts an equality constraint on every scope column the
  corpus requires. A search without a scope, with one that misses a required column, or with an
  undeclared column is refused with a typed exception before any query runs. Scope values are
  always bound parameters.
- **Keyword search with a versioned ranking.** PostgreSQL full-text search. A ranking version is
  an immutable definition: the text search configuration, the field weights, the normalisation,
  how the query is built, which terms are dropped as too common, and the score floor. A row
  scoring at or above the floor is returned. Changing any value means a new version name; the
  registry refuses to redefine a name.
- **Vector search** (pgvector, cosine) over a vector column the host fills, with a query vector
  the caller made. The package embeds nothing and calls no model.
- **Fused search**: the keyword and the vector list merged by reciprocal rank fusion, under a
  versioned fusion definition.
- **Fused search with rerank**: the fused list's candidates scored by a reranker the host
  supplies, and the best kept by that score. The package calls no model itself.
- **Answers with checked citations.** The package decides whether to answer, asks a writer the
  host supplies, checks each claim against the passages and records the outcome.
- **A record of every search that returns.** One row in `retrieval_searches`, written in the same
  call, with the ranking version, also when the result is empty. The id comes back with the
  results. "The search record" below states where this ends.

The user's words are data throughout: each word is a bound parameter of its own, and no operator
of the text search language is passed through.

## Install

The package is not published to a package index. Require `citable/retrieval` through a Composer
path repository that points at this folder, then:

```
php artisan vendor:publish --tag=retrieval-config
php artisan vendor:publish --tag=retrieval-migrations
php artisan migrate
```

It needs PHP 8.4, `illuminate/database` and `illuminate/support` 13, and a PostgreSQL connection.
The vector and fused modes also need the pgvector extension.

## Wire a corpus

Implement `Citable\Retrieval\Corpus` once for each set of rows:

```php
use Citable\Retrieval\Corpus;

final class ArticleCorpus implements Corpus
{
    public function name(): string { return 'articles'; }
    public function table(): string { return 'articles'; }
    public function keyColumn(): string { return 'id'; }
    public function textColumn(): string { return 'body'; }
    public function searchVectorColumn(): string { return 'search_vector'; }
    public function weightedFields(): array { return ['title' => 'A', 'body' => 'D']; }
    public function requiredScopeColumns(): array { return ['account_id']; }
    public function optionalScopeColumns(): array { return ['project_id']; }
    public function filterColumns(): array { return ['published_at', 'section', 'price']; }
    public function floatFilterColumns(): array { return ['price']; }
}
```

Put the column that separates one tenant from another first in `requiredScopeColumns()`. No
search can leave a required column out, and the first one is the column stored with each record.

The host keeps the search-vector column up to date. It must be built with the text search
configuration of the ranking version in use; `SearchVector::expression()` returns the matching
SQL expression, for example for a generated column in the host's own migration:

```php
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\SearchVector;
use Illuminate\Support\Facades\DB;

$vector = SearchVector::expression(new ArticleCorpus, ShippedRankings::keywordEnglishV1());

DB::statement("ALTER TABLE articles ADD COLUMN search_vector tsvector GENERATED ALWAYS AS ({$vector}) STORED");
DB::statement('CREATE INDEX articles_search_vector ON articles USING gin (search_vector)');
```

The key column must be unique in the table. An index on the scope columns keeps the statistics
of a search cheap, because they are counted inside the scope.

## Wire a vector corpus

For the vector and fused modes, implement `Citable\Retrieval\VectorCorpus`, which extends
`Corpus` with the vector column and its dimension count:

```php
use Citable\Retrieval\VectorCorpus;

final class ArticleCorpus implements VectorCorpus
{
    // ... the Corpus methods above ...
    public function vectorColumn(): string { return 'embedding'; }
    public function vectorDimensions(): int { return 768; }
}
```

The host fills the column with vectors from one model; a row whose vector is null is never found
by a vector, and a row whose vector is all zeros has no cosine and is never found either. Laravel's
schema builder makes the column:

```php
Schema::ensureVectorExtensionExists();
Schema::table('articles', function (Blueprint $table) {
    $table->vector('embedding', dimensions: 768)->nullable();
});
```

For several vectors per row, implement `Citable\Retrieval\MultiVectorCorpus` instead. It extends
`VectorCorpus` with three methods. Here each article can have any number of passages, and only
those embedded by one model count.

```php
public function vectorTable(): string { return 'article_passages'; }
public function vectorKeyColumn(): string { return 'article_id'; }
public function vectorColumn(): string { return 'embedding'; }
public function vectorDimensions(): int { return 768; }
public function vectorConstraints(): array { return ['model_id' => $this->modelId]; }
```

The vector table or view may be schema-qualified. Its key column must reference the unique
corpus key. The host enforces that link and should index it. The constraints compare columns of
that table with an integer or a text, bound in the search's own statement; an empty list takes
every vector. The package checks every name and refuses malformed names, other values or a shared
key and vector column with `InvalidCorpus`.

The scope and filters select corpus rows before distance is measured. Only vectors joined to
those keys contribute. The package does not repeat the predicates on the vector table, even
if it has columns with the same names. The contract requires globally unique corpus keys and
does not assume that the vector table copies any scope columns. The host can apply row policies
to both tables.

The nearest usable vector represents each row. The smallest cosine distance wins, ignoring
nulls and vectors of zeros. The limit, floor, candidate count and fusion ranks all apply to
distinct corpus rows. A row without a usable vector can still match by its words. The excerpt
and the reranker's text come from the corpus row. The record keeps its key once.

Then register a vector ranking version that names the model, and a fusion version, once at boot:

```php
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\VectorRankingVersion;

$rankings = app(RankingRegistry::class);
$rankings->register(new VectorRankingVersion(
    'articles-vector-v1',
    model: 'some-embedding-model@sha256:...', // a name and a version or hash, as one string
    dimensions: 768,
    similarityFloor: 0.3,
));
$rankings->register(new FusionVersion('articles-fused-v1', 'keyword-en-v1', 'articles-vector-v1'));
```

The package ships no vector or fusion version: a vector version belongs to the model the host
uses. A vector or fused search names its version in the request.

## Search inside a scope

```php
use Citable\Retrieval\Operator;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;

$scope = Scope::where('account_id', $accountId)
    ->filter('section', Operator::In, ['news', 'guides'])
    ->filter('published_at', Operator::AtLeast, '2026-01-01T00:00:00Z');

$result = app(Retriever::class)->search(
    new ArticleCorpus,
    new SearchRequest('late parcel delivery', $scope, limit: 10),
);

foreach ($result->hits as $hit) {
    // $hit->key, $hit->score, $hit->excerpt
}

$result->recordId;        // the id of the search record, a random UUID
$result->outcome;         // Outcome::Hits, EmptyQuery, NoMatch or BelowFloor
$result->floorRefused();  // rows matched and the floor refused them all
```

A request names its mode; without one it is a keyword search. The result says which mode ran
(`$result->mode`) and which version (`$result->rankingVersion`). A vector search takes no words,
only the query vector; a fused search takes both:

```php
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;

$vector = new QueryVector($embedding, 'some-embedding-model@sha256:...');

$nearest = app(Retriever::class)->search(new ArticleCorpus, new SearchRequest(
    '', $scope, limit: 10, mode: Mode::Vector, ranking: 'articles-vector-v1', vector: $vector,
));

$fused = app(Retriever::class)->search(new ArticleCorpus, new SearchRequest(
    'late parcel delivery', $scope, limit: 10, mode: Mode::Fused, ranking: 'articles-fused-v1', vector: $vector,
));

foreach ($fused->hits as $hit) {
    $hit->lists['keyword'] ?? null; // ListRank: rank and score in the keyword list, when it was there
    $hit->lists['vector'] ?? null;  // the same for the vector list
}
```

Equality constraints go on the corpus's scope columns, filters on its filter columns. A column
takes one equality constraint; a second one on the same column is refused.

Scope and filter values are strings, integers and booleans, and finite floats on the columns the
corpus declares for floats. A date goes in as a string. Nothing else is accepted and nothing is
cast: the package takes each value as it comes and checks its exact type, so a `1.0` from a
caller without strict types is refused, never turned into `1`. A string holding a NUL character
or invalid UTF-8, or longer than 255 characters, is refused. A scope has at most 16 filters, an
`In` filter takes a list (not a keyed array) of at most 100 values, and a scope binds at most 200
values in all. The values are copied when they are checked, so the record holds what was
searched.

Hits are ordered by score, highest first, then by key. The limit defaults to 10 and is at most
100; a limit outside 1 to 100 is refused. A score is the exact double PostgreSQL computed and
compared with the floor, whatever the session's float output setting. The excerpt is plain text
cut by PostgreSQL from the stored text, without highlight markers.

Every exception the package raises extends `Citable\Retrieval\Exceptions\RetrievalException`.
Refusals before any query: `ScopeRequired`, `UndeclaredColumn`, `InvalidScope`,
`InvalidIdentifier`, `InvalidCorpus`, `InvalidQuery`, `InvalidVector`, `LimitOutOfBounds`,
`UnknownRanking`, `InvalidConfiguration`, `InvalidBudget`, `InvalidThreshold`. A failed rerank step is `RerankFailed`
(see "The fused mode with rerank"). A ranking name in a request must look like a ranking version name (lower
case letters, digits, dots, dashes, underscores, at most 64); any other value is refused without
being repeated in the message. A database error during the search or while writing its record,
also running out of the time budget, is rethrown as `SearchFailed`. It is built from the
SQLSTATE code alone; the driver's own exception, whose message and trace can hold the query
words and the scope values, is neither attached nor passed to it.

## The time budget

Each search has one time budget for the whole call, the `timeout_ms` setting (5000 by default).
The package applies it as a local statement timeout inside its own transaction: the search
statement gets the budget, and the record insert gets what the search left of it. A search over
the budget fails with `SearchFailed` (`timedOut()` is true), returns nothing and writes no
record. A caller's own transaction gets its previous timeout back.

The budget starts when the package's first statement is sent, so establishing the connection is
outside it. It bounds the search and record statements, not the commit. The record's `scope` and
`results` are written with every number at full precision, whatever the host's PHP settings.

The budget matters because the result limit bounds the answer, not the work. To weigh a term by
its rarity, a search counts the rows of the scope and, for every word of the query, the rows of
the scope that contain it; it then scores every row that matches a kept word before it takes the
top ones. In a scope of a few thousand rows that is quick. In a scope of millions of rows, a
query of many frequent words can read a large share of them. Narrow the scope with filters, keep
an index on the scope columns beside the GIN index on the search vector, and lower `timeout_ms`
where a slow search is worse than none.

## The ranking

`keyword-en-v1` is the version that ships:

| Part | Value |
| --- | --- |
| Text search configuration | `english` (word forms match, stop words are dropped) |
| Field weights | A 1.0, B 0.4, C 0.2, D 0.1 (each between 0 and 1) |
| Normalisation | 1 (the score is divided by 1 + the logarithm of the text length) |
| Query | cut at every character that is not a letter, a digit or a combining mark (a mark stays inside its word, so a decomposed accent does not split it); each word is one term, any term may match, at most 32 distinct words are read |
| Common terms | in a scope of 25 rows or more, a term found in more than half of the rows is dropped |
| Score floor | 0.01 |

A row's score is the sum, over the kept terms it matches, of the term's rarity in the scope
(between 0 and 1) times `ts_rank` for that term. Rarity and the common-term share are counted
over the rows the scope can see, so rows outside the scope never change a score. The sum is
computed in double precision over the terms in a fixed order, and PostgreSQL itself compares it
with the floor, so the same data gives the same decision on every run.

A query with nothing left after stop words and common terms returns nothing (`EmptyQuery`). A
search where rows matched but none reached the floor returns nothing and says so (`BelowFloor`).

A host can register further versions under new names and pick one per request or in the config:

```php
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;

app(RankingRegistry::class)->register(new RankingVersion('keyword-en-strict', scoreFloor: 0.05));
```

## The vector mode

The nearest rows to the query vector by pgvector's cosine distance, built with Laravel's query
builder (`selectVectorDistance`), the vector always bound as a
parameter. The scope and filters are the same SQL as in the keyword mode and sit inside the query,
before the limit, so the result is the nearest rows that are already in the scope. Rows come
nearest first, then by key. A hit's score is its similarity, 1 minus the cosine distance, and a
row whose similarity is at or above the version's floor is returned, compared by PostgreSQL in
the same way as the keyword floor. The excerpt is the first 300 characters of the text.

A request is refused before any query (`InvalidVector`) when its vector is missing, has another
number of values than the version names, holds anything other than floats and integers, holds a
value that is not finite in single precision (pgvector stores single precision, and the values are
sent as such), has no length pgvector can measure (all zeros, values so small that their squares
vanish, or so large that their sum could overflow single precision in any order of addition), or comes from another model than the version
names. A connection that is not PostgreSQL is refused with `InvalidConfiguration`. A corpus that is
not a `VectorCorpus`, or whose dimension count differs from the version's, is refused with
`InvalidCorpus`. Outcomes: `Hits`, `BelowFloor` (rows have vectors and the floor refused them
all), `NoMatch` (no row in the scope has a vector).

**Exact, not approximate.** The query first computes the distance of every row of the scope that
has a vector, in a materialised step with no order and no limit, and only then sorts that output by
distance and key and cuts it to the limit. No order reaches the scan of the table, so no planner
can answer it from an HNSW or IVFFlat index: the result is exact, a filter can never leave it short
of rows, and ties are the same on every run. An approximate index on the vector
column is not used by this mode and needs no setting for it. The work grows with the number of
rows in the scope, as the keyword mode's does: keep an index on the scope columns, narrow the
scope with filters, and lower `timeout_ms` where a slow search is worse than none.

## The fused mode

A fusion version names the keyword version and the vector version it fuses, the constant k (60
by default), how many rows each list contributes (100) and the largest limit a fused search may
ask for (100). Each list is cut by its own floor first. A key's fused score is the sum of
1 / (k + rank) over the lists it appears in, with ranks counted from 1; the highest sum comes
first, and equal sums go by key (integers by value, text byte by byte). The fused mode has no floor
of its own. Both lists are read in one statement, so they see one snapshot.

The excerpt is the keyword excerpt where the keyword list found the row, otherwise the start of
the text. The keyword list cuts an excerpt for each of its candidates, also those fusion leaves
out, so a fusion version with many candidates costs time out of the search's budget. When no words are left after stop words and very common terms are dropped, the fused
search still returns the vector list's ranks, and its outcome is `EmptyQueryVectorHits`. With no
hits at all, the outcome is `BelowFloor` when a floor refused rows of either list, `EmptyQuery` when
no words were left, and `NoMatch` otherwise.

## The fused mode with rerank

`Mode::FusedRerank` runs the fused search of the fusion version the request names, with the same
scope, filters and refusals, and keeps the fused list's best `candidates` rows (the fusion
version's value, 100 by default). It reads the text column of those rows inside the same scope and
in the same statement as the two lists, so the text the reranker scores is the text of the rows the
result returns, and hands them with the request's words to the host's reranker. Of the scores it
answers, the request's limit is kept: the highest score first, equal scores by fused rank, then by
key. When the fused search finds nothing, the reranker is not called.

A reranker implements `Citable\Retrieval\Rerank\Reranker` and answers a `RerankAnswer`: its own
name and version as one string (as a vector version names its model), and one `RerankScore` per
candidate, named by its key. Register it by binding it in the container; the service provider
gives it to the retriever:

```php
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\RerankScore;

final class ModelReranker implements Reranker
{
    public function __construct(private SomeModelClient $model) {}

    public function rerank(string $query, array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        $scores = $this->model->score($query, array_map(fn (Candidate $c): string => $c->text, $candidates), $budgetMilliseconds);

        return new RerankAnswer('some-reranker@sha256:...', array_map(
            fn (Candidate $c, float $score): RerankScore => new RerankScore($c->key, $score),
            $candidates,
            $scores,
        ));
    }
}

// In a service provider's register():
$this->app->bind(Reranker::class, ModelReranker::class);
```

```php
$reranked = app(Retriever::class)->search(new ArticleCorpus, new SearchRequest(
    'late parcel delivery', $scope, limit: 10, mode: Mode::FusedRerank, ranking: 'articles-fused-v1', vector: $vector,
));

$reranked->reranker;                   // the name and version the reranker answered with
foreach ($reranked->hits as $hit) {
    $hit->score;                       // the reranker's score
    $hit->lists['fused'];              // ListRank: the fused rank and score
    $hit->lists['keyword'] ?? null;    // and the two lists' ranks, as in the fused mode
}
```

A search in this mode is refused before any query (`InvalidConfiguration`) when no reranker is
bound, and (`InvalidQuery`) when its query has no words to rerank by.

**The budget.** The rerank step has a time budget of its own, the `rerank_timeout_ms` setting
(5000 by default), which a request can set for itself with `rerankBudgetMilliseconds` (1 to
300000; `InvalidBudget` otherwise, and in any other mode). The budget is passed to the reranker,
and the reranker must honour it: PHP gives the package no way to stop a call that never returns.
An answer or a failure that arrives after the budget is `TIMED_OUT`, whatever the reranker said.
The reranker's time is not taken from `timeout_ms`, which still bounds the statements; a search
whose statements left nothing of it fails with `SearchFailed` before the reranker is called.

**Transactions.** Outside a caller's transaction the candidates are read in one transaction, the
reranker runs with no transaction of the package's open, and the record is written in a second
transaction. The guarantee stays: every search that returns has its record, and a search that fails
writes none. Inside a caller's transaction all three run under the package's savepoint, so the
reranker then runs inside the caller's transaction, which stays open for as long as it takes. A
caller who rolls back its own transaction after a search also rolls back that search's record.

**Failures.** A reranker that throws, answers late, or gives an answer with anything other than
exactly one finite score for each candidate (a candidate left out, a key that was not a candidate,
a key scored twice, a value that is not a `RerankScore`, a name that is empty, longer than 255
characters or holds control characters) ends the search with `RerankFailed`, whose `reason` says
which. Nothing of the answer is kept and no record is written, as for any search that fails. The
exception is built from its reason alone: it names no text and does not carry the reranker's own
exception. A reranker can throw a `RerankFailed` itself (`BUSY`, `UNREACHABLE`, `TIMED_OUT`): its
reason is kept in a new exception, never the reranker's own, whose trace can hold the texts. The package never falls back to the fused list by itself: a host that
wants the fused list when reranking fails or is switched off runs the fused mode.

**Testing a host.** `Citable\Retrieval\Rerank\ScriptedReranker` calls no model: it answers
scores given in advance by key (and a default, or none, for the rest), and can be scripted to wait,
to throw, or to give a whole answer of the test's own. It keeps every call with its query,
candidates and budget, so a test can read what reached the reranker. It is for tests only.

```php
$this->app->instance(Reranker::class, new ScriptedReranker([12 => 0.9, 7 => 0.4], otherwise: 0.0));
$this->app->instance(Reranker::class, new ScriptedReranker(delayMilliseconds: 200));
$this->app->instance(Reranker::class, new ScriptedReranker(failure: new RerankFailed(RerankFailed::BUSY)));
```

## Wire a writer

Bind an implementation of `Citable\Retrieval\Answer\Writer` in a service provider before
resolving `Answerer`. The host chooses how to write claims. For example, an adapter can turn
the rows from its own client into the package's values.

```php
use Citable\Retrieval\Answer\Answerer;
use Citable\Retrieval\Answer\AnswerRequest;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;

final class ArticleWriter implements Writer
{
    public function __construct(private ArticleClient $client) {}

    public function write(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $budgetMilliseconds): WrittenAnswer
    {
        $rows = $this->client->draft($question, $passages, $budgetMilliseconds);

        return new WrittenAnswer('articles@2', array_map(
            static fn (array $row): Claim => new Claim($row['text'], array_map(
                static fn (array $source): Citation => new Citation($source['key'], $source['quote']),
                $row['citations'],
            )),
            $rows,
        ));
    }
}

// In register()
$this->app->bind(Writer::class, ArticleWriter::class);
```

The question goes to the writer. Its search can use different words, or just a vector.

```php
$answer = app(Answerer::class)->answer(new ArticleCorpus, new AnswerRequest(
    question: 'When did the parcel arrive?',
    search: new SearchRequest('parcel arrival', $scope, limit: 5),
    writerBudgetMilliseconds: 30000,
));

$answer->isRefusal();
$answer->outcome;
$answer->claims;
$answer->dropped;
$answer->citedKeys(); // distinct keys in order of first citation
$answer->search;      // the SearchResult
$answer->writer;      // null if the writer never ran
$answer->recordId;
```

A question must be non-blank UTF-8 without NUL characters, within `max_query_length`.
The writer receives one `Passage` per remaining hit, with its key and full text in hit order.
One query reads the keys again with the original scope and filters. A row deleted or moved
out of scope since the search is left out. A change to the text reaches the writer, and that
same text is used for the checks.

## Thresholds

A threshold belongs to a mode, a model and a corpus. Measure it on representative questions.
The package supplies no default. Give it as `threshold: $measuredThreshold` on `AnswerRequest`.

| Mode | `SearchResult::decidingScore` | Rule |
| --- | --- | --- |
| Keyword | First hit's keyword score | The ranking floor already decided. Omit the threshold. |
| Vector | First hit's similarity | At or above the threshold |
| Fused | Best similarity in the whole vector list before fusion, even if the limit cuts that row | At or above the threshold |
| Fused with rerank | Best reranker score | At or above the threshold |

No hits means a null score. Fused hits from words alone also have a null score.
A keyword threshold, or a missing or non-finite threshold in any other mode, raises
`InvalidThreshold` before SQL. A missing writer raises `InvalidConfiguration`.

## Citation checks

For each claim the first failed check sets its `DropReason`.

1. At least one citation (`NoCitation`).
2. Every key belonged to a passage the writer saw (`UnknownKey`).
3. Each quote is non-blank and occurs byte for byte in its own passage (`InvalidQuote`).
   Case, spacing and Unicode representation matter.
4. The claim text is non-blank (`BlankClaim`).

A single bad citation drops the whole claim. Two citations of the same passage are fine.
The kept claims stay in order. Each `DroppedClaim` holds the claim and its reason for the
caller to inspect. An exact quote can still fail to support the claim. These checks cannot
judge meaning or truth.

Keys match by type and value. For an integer column, if a model returns a key as text,
convert it in the adapter only if `(string) (int) $key === $key`. This round trip rejects
overflow, leading zeroes and trailing characters. Leave text keys as text.

## Refusals and failures

`AnswerOutcome::Answered` means at least one claim passed. The other outcomes are refusals.

- `NothingFound` means no hits or no passages left to send.
- `BelowThreshold` means a score too low or no vector score for fused hits.
- `NoClaims` means the writer returned no claims or all were dropped.

The first two skip the writer. A search with no hits or an insufficient score also skips
the passage read. A refusal has an answer record.

A writer must return a name and version as one string of 1 to 255 characters without control
characters, and a list of claims with lists of citations. Text must be valid UTF-8 without
NUL characters. The limits on `WrittenAnswer` are inclusive.

| Constant | Maximum |
| --- | ---: |
| `MAX_CLAIMS` | 100 |
| `MAX_CITATIONS_PER_CLAIM` | 32 |
| `MAX_CLAIM_LENGTH` | 4096 characters |
| `MAX_QUOTE_LENGTH` | 2048 characters |

Malformed values and exceeded limits fail the whole call with
`Citable\Retrieval\Exceptions\AnswerFailed` and reason `MALFORMED`. A writer can throw
`AnswerFailed` itself, for example with `BUSY` or `UNREACHABLE`. Only the reason survives in a
fresh exception. A wrong return type is `MALFORMED`, other unexpected exceptions are `FAILED`.
An answer or failure after the budget is always `TIMED_OUT`. The writer must enforce its own
deadline because PHP cannot interrupt a call that never returns. `answer_timeout_ms` defaults
to 60000. Both that setting and the request override take 1 to 600000 milliseconds. An invalid
override raises `InvalidBudget` before SQL.

The passage read and record insert share what remains of the search's statement budget.
Reranking and writing the claims have separate budgets. Outside a caller's transaction the
writer runs between the passage read's transaction and the answer insert's transaction.
Inside a caller's transaction those steps share a savepoint after the search, and the writer
works under the caller's own `statement_timeout`. A failed
writer leaves the completed search record and no answer record. A caller's rollback removes
both database records. Database errors raise `SearchFailed`. The search record's limits on
transactions, external recorders and logging also apply here.

## The search record

`retrieval_searches` holds one row per search: a random UUID as its id, the time, the corpus
name, the mode, the ranking version, the scope as JSON, the limit, the returned keys with their
scores, their count, whether the floor refused everything, and the duration in microseconds.

The ranking version is the keyword, vector or fusion version's name; a vector version's definition
names its model, and a fusion version's names its parts. For a fused search each result also holds
its rank and score in each list it came from. For a search in the fused mode with rerank, the mode
is `fused_rerank`, the `reranker` column holds the name and version the reranker answered with,
each result's score is the reranker's score, and its lists add `fused` with its fused rank and
score. In every other mode, and when there was nothing to rerank, `reranker` is null; records
written before the column existed read back with null there. The package writes the column only
when a reranker ran, so the other modes keep working on a table whose migration has not run yet. The query vector is never stored. A vector search
has no words, so its record keeps no query text and no digest whatever the settings say.

Two settings decide what is kept of the query itself, and they are independent:

| Setting | Default | What the record stores |
| --- | --- | --- |
| `store_query_text` | on | The query text as given, in `query_text`. Off: that column is null. |
| `query_digest` | off | An HMAC-SHA-256 of the query text, keyed with `query_digest_key`, in `query_digest`. It lets a host tell equal queries apart from different ones without reading them. Off: that column is null. |

With `query_digest` on and no key of at least 32 bytes configured, every search is refused with
`InvalidConfiguration`; an unkeyed digest is never stored. With both settings off the record
holds nothing of the query. A host that treats queries as sensitive should also mask them before
they reach the package.

**Where the guarantee ends.**

- A search that throws before its transaction commits writes no record. Outside a caller's
  transaction the search statement and the record insert run in one transaction the package
  begins and ends itself, so a refusal, a database error, a search over its time budget, a query
  listener that throws after the insert, or a host listener that throws on the begin or just
  before the commit all end without a row, and the connection is left with no open transaction.
  In the fused mode with rerank the read and the record are two transactions with the reranker
  between them (see "The fused mode with rerank"); the record's transaction begins only once the
  reranker has answered well, so a failed search still leaves no row.
- A host listener that throws after the commit (Laravel's `TransactionCommitted` event) is
  outside the package's control: the call throws and the record exists.
- When the caller already has a transaction open on that connection, through the framework or
  directly on its PDO handle (the package asks the handle), the package works under a
  savepoint of its own with a random name, which it releases on every path; the framework's
  transaction level is not touched. If the caller rolls back, the record disappears, while the id
  it was given stays in its hands. Search outside a transaction, or commit, when the record must
  outlive the request. A search inside a caller's transaction that has already failed is refused
  with `SearchFailed` (SQLSTATE 25P02): roll that transaction back first.
- A recorder of your own that writes somewhere else is outside that transaction; what it has
  written stays if a later step throws.

**What others see.** The query words, the query vector and the scope values travel to PostgreSQL
as bound parameters. Laravel's query listeners (`DB::listen`, a debug bar, a query log) receive
those bindings for every search, the vector of a successful search included, as they receive every
bound value, and PostgreSQL's own logs can hold them when statement or parameter logging is on.
Turning `store_query_text` off does not change that; it is for the host to configure both. The
request is a sensitive parameter of `search()`, so a stack trace that keeps arguments shows it
redacted.

**One connection.** Every statement of a search, the time limit included, runs on the write
connection of the configured connection, also where the host has set a separate read connection:
the search stays inside the caller's transaction and its own time limit.

**Row policies.** The record stores the corpus name as `corpus`, the corpus's first required
scope column as `scope_column` and that column's value as `scope_value` (text, at most 255
characters). They do not depend on the order in which a caller wrote the scope. The three
together tell one tenant's records from another's, and the table's index starts with them. The
corpus is part of it: two corpora can both have an `account_id` of 7 that means two different
customers, so a policy on the scope column and value alone would show one's records to the
other. A policy names all three, one corpus at a time:

```sql
ALTER TABLE retrieval_searches ENABLE ROW LEVEL SECURITY;

CREATE POLICY article_searches ON retrieval_searches
    USING (
        corpus = 'articles'
        AND scope_column = 'account_id'
        AND scope_value = current_setting('app.account_id')
    );
```

It separates tenants only when that first required column is the tenant column of the corpus.
The full scope, with optional columns and filters, is in the `scope` JSON.

The package only ever inserts a record, and a trigger refuses any update of a row. The trigger
and its function are named after the table with the connection's prefix
(`<prefix>retrieval_searches_refuse_update`), in the schema the connection creates its tables
in. Removing rows (for retention, or when a tenant leaves) is the host's decision and is not
blocked.

To store records elsewhere, bind your own `Citable\Retrieval\Record\SearchRecorder`.

## The answer record

A new installation publishes the table's migration with the others. An existing one adds a migration
of its own, since publishing again can copy the older files a second time under new dates:

```php
return new class extends Migration
{
    // The framework opens the migration's transaction on this connection.
    public function getConnection(): ?string
    {
        return config('retrieval.connection');
    }

    public function up(): void
    {
        RecordSchema::createAnswers(DB::connection($this->getConnection()));
    }

    public function down(): void
    {
        RecordSchema::dropAnswers(DB::connection($this->getConnection()));
    }
};
```

`RecordSchema` lives in `Citable\Retrieval\Record`. Hosts that only search can leave out the
`retrieval_answers` table. Each returned answer has a
random UUID, time, search record id, corpus, scope column and value for row policies, mode,
deciding score, threshold, outcome, writer, kept claims and citations as JSON, counts by drop
reason and the writer's duration in microseconds. The writer and duration are null when
the writer did not run. The same row policy as for searches can use the three scope fields.
The table refuses updates.

The answer record never holds a question or a dropped claim's text. Only the search record
can keep the search words, subject to `store_query_text`. With `store_answer_text` on
(the default), kept claims include text and citation quotes. Switch it off to keep just the
citation keys grouped by claim. The setting applies before a custom recorder receives its
`AnswerRecord`. Bind `Citable\Retrieval\Record\AnswerRecorder` to replace the database recorder.
An exception your recorder throws reaches the caller as it is, so keep the texts out of it.

## Testing an application's answers

Use `Citable\Retrieval\Testing\AssertsAnswers` in a PHPUnit test case. Bind a
`Citable\Retrieval\Testing\ScriptedWriter` before the application builds the service that asks: a
service built earlier keeps the writer that was bound then. For example, with
article 12 in the scope, its text might include the words “arrived on Friday”.

```php
$writer = new ScriptedWriter(new WrittenAnswer('fixture@1', [
    new Claim('It arrived on Friday.', [new Citation(12, 'arrived on Friday')]),
    new Claim('No source', []),
]));
$this->app->instance(Writer::class, $writer);

$answer = $this->app->make(ArticleQuestions::class)->ask('When did it arrive?');
self::assertAnsweredWithKeys($answer, [12]);
self::assertDroppedFor($answer, DropReason::NoCitation);
```

A separate test can use a fresh scripted writer and a scope with no matching articles.

```php
$writer = new ScriptedWriter;
$this->app->instance(Writer::class, $writer);

$answer = $this->app->make(ArticleQuestions::class)->ask('When did it arrive?');
self::assertRefusedFor($answer, AnswerOutcome::NothingFound);
self::assertWriterNotCalled($writer);
```

`DropReason` and `AnswerOutcome` live in `Citable\Retrieval\Answer`. The keys assertion expects
exactly the distinct keys in order of first citation. A closure in place of the fixed answer
receives the question, passages and budget. Use `delayMilliseconds` to simulate a slow call
and `failure` to throw after the delay. `calls()` retains every question, passage list and budget.
Keep the scripted writer out of production.

## Settings

`config/retrieval.php`: `connection`, `ranking`, `default_limit`, `max_query_length` (1000
characters; a longer query is refused), `timeout_ms` (the time budget of one search, 5000),
`rerank_timeout_ms` (the time budget of the rerank step, 5000), `store_query_text`, `query_digest`,
`query_digest_key`, `answer_timeout_ms` and `store_answer_text`.

A host upgrading from a version without reranking adds a migration of its own that calls
`RecordSchema::addReranker()` and `dropReranker()` in the same way, for the nullable `reranker` column.

## Tests

The tests need a PostgreSQL server and no other code. From the repository root,
`bash scripts/check_retrieval.sh` builds an image from this folder only, starts PostgreSQL beside
it, and runs the manifest validation, the dependency audit, the style check, the static analysis
and the tests.
