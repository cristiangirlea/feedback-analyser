<?php

use App\Enums\Role;
use App\Enums\RowStatus;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Settings;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

/*
 * The comment list, its filters, its count and its search, and one comment. Comments are made
 * with the application's models from synthetic text that is already masked, as the masking
 * stage will store it: a masked part holds a placeholder, and a span says where it is and what
 * label it has. The original text is never stored, so no answer can hold it; the tests check
 * that an answer carries the masked text, the places and the labels, and nothing else.
 */

/**
 * The spans of every `[LABEL]` placeholder in a masked text, in code points with the end excluded.
 *
 * @return list<array{int, int, string}>
 */
function placeholders(string $masked): array
{
    preg_match_all('/\[([A-Z_]+)\]/u', $masked, $found, PREG_OFFSET_CAPTURE);

    return array_map(function (array $match) use ($masked): array {
        $start = mb_strlen(substr($masked, 0, $match[1]));

        return [$start, $start + mb_strlen($match[0]), trim($match[0], '[]')];
    }, $found[0]);
}

/**
 * Every row of a list, following its cursor; also the total each page said.
 *
 * @return array{list<int>, list<int>}
 */
function everyPage(string $token, string $uri, int $perPage = 1): array
{
    $ids = [];
    $totals = [];
    $cursor = null;
    $separator = str_contains($uri, '?') ? '&' : '?';

    do {
        $page = call($token, 'GET', $uri.$separator.'per_page='.$perPage.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk();
        array_push($ids, ...array_column($page->json('data'), 'id'));
        $totals[] = $page->json('meta.total');
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null && count($totals) < 50);

    return [$ids, $totals];
}

beforeEach(function () {
    $this->owner = actor(Role::Owner);
    $this->workspace = $this->owner->workspace;
    $this->viewer = actor(Role::Viewer, $this->workspace);
    $this->base = "api/v1/workspaces/{$this->workspace->id}/comments";

    $this->web = sourceIn($this->workspace, 'Web reviews');
    $this->mail = sourceIn($this->workspace, 'Mail survey');

    // An import of two rows, which the masking stage would turn into two comments.
    $this->import = importFile($this->owner, $this->web, "comment\nfirst\nsecond\n");
    $keys = app(WorkspaceContext::class)->run($this->workspace->id, function (): array {
        $rows = ImportRow::query()->where('import_id', $this->import)->orderBy('line_number')->get();
        $rows->each(fn (ImportRow $row) => $row->update(['status' => RowStatus::Stored]));

        return $rows->pluck('dedup_key')->all();
    });

    $make = fn (string $text, $source, array $attributes = []): Comment => commentIn($this->workspace, $source, $text, placeholders($text), $attributes);

    $this->texts = [
        'parcel' => 'The parcel arrived late and [PERSON] never called back.',
        'shoes' => 'Lovely shoes, sent to [EMAIL] on time.',
        'depot' => 'Delivery was late again; ask for [PERSON] at the depot.',
        'french' => 'Le colis est arrivé en retard 😞, merci [PERSON].',
        'undated' => 'Nothing to add.',
    ];
    $this->c = [
        'parcel' => $make($this->texts['parcel'], $this->web, ['dedup_key' => $keys[0], 'commented_at' => '2026-11-02 09:00:00', 'rating' => 1, 'language' => 'en', 'labels' => ['product' => 'Shoes', 'channel' => 'web']]),
        'shoes' => $make($this->texts['shoes'], $this->web, ['dedup_key' => $keys[1], 'commented_at' => '2026-11-15 00:00:00', 'rating' => 5, 'language' => 'en', 'labels' => ['product' => 'Shoes']]),
        'depot' => $make($this->texts['depot'], $this->mail, ['commented_at' => '2026-12-01 23:59:59', 'rating' => 2, 'language' => 'en', 'labels' => ['product' => 'Bags']]),
        'french' => $make($this->texts['french'], $this->mail, ['commented_at' => '2026-12-05 12:00:00', 'rating' => 3, 'language' => 'fr']),
        'undated' => $make($this->texts['undated'], $this->web),
    ];
    $this->id = fn (string ...$names): array => array_map(fn (string $name): int => $this->c[$name]->id, $names);
});

it('lists the comments of the workspace with their masked text, places and labels, and nothing else', function () {
    $response = call($this->viewer->token, 'GET', $this->base)->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe(($this->id)('parcel', 'shoes', 'depot', 'french', 'undated'))
        ->and($response->json('meta.total'))->toBe(5);

    $parcel = $response->json('data.0');
    expect(array_keys($parcel))->toBe(['id', 'source_id', 'import_id', 'masked_text', 'spans', 'commented_at', 'rating', 'language', 'labels', 'created_at'])
        ->and($parcel['masked_text'])->toBe($this->texts['parcel'])
        ->and($parcel['spans'])->toBe([['start' => 28, 'end' => 36, 'label' => 'PERSON']])
        ->and($parcel['source_id'])->toBe($this->web->id)
        ->and($parcel['import_id'])->toBe($this->import)
        ->and($parcel['commented_at'])->toBe('2026-11-02T09:00:00Z')
        ->and($parcel['labels'])->toBe(['channel' => 'web', 'product' => 'Shoes']);

    // Which rule or model found a part, and its score, stay in the application; so does the vector.
    expect($response->getContent())->not->toContain('test_rule', '0.99', 'search_vector', 'dedup_key')
        ->and($response->json('data.4.labels'))->toBe([])
        ->and($response->json('data.4.import_id'))->toBeNull()
        ->and(str_contains($response->getContent(), '"labels":{}'))->toBeTrue();
});

it('gives offsets in code points, so a masked part after an emoji or a combining mark is where the API says', function () {
    $text = "Cafe\u{0301} \u{1F44D}\u{1F3FD} for [PERSON] and [EMAIL]";
    $comment = commentIn($this->workspace, $this->web, $text, placeholders($text));

    $spans = call($this->viewer->token, 'GET', "{$this->base}/{$comment->id}")->assertOk()->json('data.spans');

    expect($spans)->toBe([['start' => 13, 'end' => 21, 'label' => 'PERSON'], ['start' => 26, 'end' => 33, 'label' => 'EMAIL']]);
    foreach ($spans as $span) {
        expect(mb_substr($text, $span['start'], $span['end'] - $span['start']))->toBe("[{$span['label']}]");
    }
});

it('filters by each field, and the count always equals the rows listed', function (string $query, array $expected) {
    [$ids, $totals] = everyPage($this->owner->token, "{$this->base}?{$query}");

    expect($ids)->toBe(($this->id)(...$expected))
        ->and(array_unique($totals))->toBe([count($expected)]);
})->with([
    'source' => fn () => ['source='.$this->web->id, ['parcel', 'shoes', 'undated']],
    'import' => fn () => ['import='.$this->import, ['parcel', 'shoes']],
    'period, both ends included' => ['from=2026-11-15&to=2026-12-01', ['shoes', 'depot']],
    'period from a day' => ['from=2026-12-02', ['french']],
    'period to a day' => ['to=2026-11-02', ['parcel']],
    'rating' => ['rating=5', ['shoes']],
    'language' => ['language=fr', ['french']],
    'a label value' => ['label[product]=Shoes', ['parcel', 'shoes']],
    'two label values' => ['label[product]=Shoes&label[channel]=web', ['parcel']],
    'a label value nobody has' => ['label[product]=Hats', []],
    'several fields' => fn () => ['source='.$this->mail->id.'&rating=2&language=en', ['depot']],
    'a source of no comment' => ['source=999999', []],
]);

it('pages the list by a cursor, with the same total on every page', function () {
    $first = call($this->owner->token, 'GET', "{$this->base}?per_page=2")->assertOk();
    $second = call($this->owner->token, 'GET', "{$this->base}?per_page=2&cursor=".urlencode($first->json('meta.next_cursor')))->assertOk();

    expect(array_column($first->json('data'), 'id'))->toBe(($this->id)('parcel', 'shoes'))
        ->and(array_column($second->json('data'), 'id'))->toBe(($this->id)('depot', 'french'))
        ->and([$first->json('meta.total'), $second->json('meta.total')])->toBe([5, 5]);

    call($this->owner->token, 'GET', "{$this->base}?per_page=201")->assertUnprocessable();
    call($this->owner->token, 'GET', "{$this->base}?cursor=not-a-cursor")->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
});

it('searches through the retrieval package: a planted word is found and a stop word finds nothing', function () {
    $found = call($this->viewer->token, 'GET', "{$this->base}?q=parcel")->assertOk();

    expect(array_column($found->json('data'), 'id'))->toBe(($this->id)('parcel'))
        ->and($found->json('meta.total'))->toBe(1)
        ->and($found->json('meta.search.outcome'))->toBe('hits')
        ->and($found->json('meta.search.ranking_version'))->toBe('keyword-en-v1')
        ->and($found->json('data.0.spans'))->toBe([['start' => 28, 'end' => 36, 'label' => 'PERSON']]);

    // Word forms match: "parcels" is the same word to the English configuration.
    expect(array_column(call($this->viewer->token, 'GET', "{$this->base}?q=parcels")->json('data'), 'id'))->toBe(($this->id)('parcel'));

    $stop = call($this->viewer->token, 'GET', "{$this->base}?q=the")->assertOk();
    expect($stop->json('data'))->toBe([])
        ->and($stop->json('meta.total'))->toBe(0)
        ->and($stop->json('meta.search.outcome'))->toBe('empty_query');

    expect(call($this->viewer->token, 'GET', "{$this->base}?q=umbrella")->json('meta.search.outcome'))->toBe('no_match');
});

it('writes the package\'s search record for every search, with the workspace and without the words', function () {
    $answer = call($this->viewer->token, 'GET', "{$this->base}?q=parcel&source={$this->web->id}")->assertOk();

    $records = app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::table('retrieval_searches')->get());

    expect($records)->toHaveCount(1);
    $record = $records->first();
    expect($record->id)->toBe($answer->json('meta.search.id'))
        ->and($record->corpus)->toBe('comments')
        ->and($record->mode)->toBe('keyword')
        ->and($record->ranking_version)->toBe('keyword-en-v1')
        ->and($record->scope_column)->toBe('workspace_id')
        ->and($record->scope_value)->toBe((string) $this->workspace->id)
        ->and($record->query_text)->toBeNull()
        ->and($record->query_digest)->toBeNull()
        ->and($record->result_count)->toBe(1)
        // jsonb keeps object keys in an order of its own.
        ->and(collect(json_decode($record->scope, true)['constraints'])->sortKeys()->all())->toBe(['source_id' => $this->web->id, 'workspace_id' => $this->workspace->id])
        ->and(array_column(json_decode($record->results, true), 'key'))->toBe(($this->id)('parcel'));

    // Every search has its record, also an empty one.
    call($this->viewer->token, 'GET', "{$this->base}?q=the")->assertOk();
    expect(app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::table('retrieval_searches')->count()))->toBe(2);
});

it('searches inside the filter, best match first, and the count equals the matches listed', function (string $query, array $expected) {
    [$ids, $totals] = everyPage($this->owner->token, "{$this->base}?q=late&{$query}");

    expect($ids)->toEqualCanonicalizing(($this->id)(...$expected))
        ->and(array_unique($totals))->toBe([count($expected)]);
})->with([
    'the whole workspace' => ['', ['parcel', 'depot']],
    'a language' => ['language=en', ['parcel', 'depot']],
    'a source' => fn () => ['source='.$this->mail->id, ['depot']],
    'an import' => fn () => ['import='.$this->import, ['parcel']],
    'a label value' => ['label[product]=Bags', ['depot']],
    'a period' => ['from=2026-11-01&to=2026-11-30', ['parcel']],
    'a rating' => ['rating=2', ['depot']],
    'a language with no match' => ['language=fr', []],
]);

it('pages a search by rank, and a cursor of the plain list is not one of a search', function () {
    $first = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->assertOk();
    $second = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&cursor=".urlencode($first->json('meta.next_cursor')))->assertOk();

    expect([...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id')])->toEqualCanonicalizing(($this->id)('parcel', 'depot'))
        ->and($second->json('meta.next_cursor'))->toBeNull()
        ->and($first->json('meta.search.limit'))->toBe(100)
        ->and($first->json('meta.search.limited'))->toBeFalse();

    $listCursor = call($this->owner->token, 'GET', "{$this->base}?per_page=1")->json('meta.next_cursor');
    call($this->owner->token, 'GET', "{$this->base}?q=late&cursor=".urlencode($listCursor))->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
});

it('searches only the workspace of the token', function () {
    $other = actor(Role::Owner);
    $theirs = commentIn($other->workspace, sourceIn($other->workspace), 'Their parcel was lost by [PERSON].', placeholders('Their parcel was lost by [PERSON].'));

    $ours = call($this->owner->token, 'GET', "{$this->base}?q=parcel")->assertOk();
    $answer = call($other->token, 'GET', "api/v1/workspaces/{$other->workspace->id}/comments?q=parcel")->assertOk();

    expect(array_column($ours->json('data'), 'id'))->toBe(($this->id)('parcel'))
        ->and(array_column($answer->json('data'), 'id'))->toBe([$theirs->id])
        ->and($answer->getContent())->not->toContain($this->texts['parcel']);

    // Each workspace sees its own record only.
    expect(app(WorkspaceContext::class)->run($other->workspace->id, fn () => DB::table('retrieval_searches')->pluck('scope_value')->all()))->toBe([(string) $other->workspace->id]);
});

it('shows one comment with its source, import, date, rating and labels', function () {
    $answer = call($this->viewer->token, 'GET', "{$this->base}/{$this->c['parcel']->id}")->assertOk();

    expect($answer->json('data'))->toMatchArray([
        'id' => $this->c['parcel']->id,
        'source_id' => $this->web->id,
        'import_id' => $this->import,
        'masked_text' => $this->texts['parcel'],
        'rating' => 1,
        'language' => 'en',
        'labels' => ['channel' => 'web', 'product' => 'Shoes'],
    ]);

    call($this->viewer->token, 'GET', "{$this->base}/999999")->assertNotFound();

    $other = actor(Role::Owner);
    $theirs = commentIn($other->workspace, sourceIn($other->workspace), 'Theirs.');
    call($this->viewer->token, 'GET', "{$this->base}/{$theirs->id}")->assertNotFound();
});

it('refuses a filter it cannot read, naming the field only', function (string $query, string $field) {
    $answer = call($this->owner->token, 'GET', "{$this->base}?{$query}")->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect($answer->getContent())->not->toContain('secret-column', 'secret-value');
})->with([
    'a date that is none' => ['from=2026-13-01', 'from'],
    'an end before the start' => ['from=2026-12-02&to=2026-12-01', 'to'],
    'a source that is no id' => ['source=web', 'source'],
    'an import id too long' => ['import=1234567890123456789', 'import'],
    'a rating that is no number' => ['rating=good', 'rating'],
    'a language with spaces' => ['language=en%20GB', 'language'],
    'six label filters' => ['label[a]=1&label[b]=1&label[c]=1&label[d]=1&label[e]=1&label[secret-column]=secret-value', 'label'],
    'a label without a column' => ['label=secret-value', 'label'],
    'a label column too long' => ['label['.str_repeat('x', 65).']=secret-value', 'label'],
    'a label with two values' => ['label[secret-column][]=secret-value', 'label'],
    'a label filter without a column' => ['label[]=secret-value', 'label'],
    'search words too long' => ['q='.str_repeat('a', 1001), 'q'],
    // Inside the words, where no trimming reaches it.
    'search words with a NUL' => ['q=la%00te', 'q'],
]);

it('fills the search vector from the masked text alone, whatever a write puts in it', function () {
    $vector = fn (int $id): string => app(WorkspaceContext::class)->run($this->workspace->id, fn (): string => DB::scalar('select search_vector::text from comments where id = ?', [$id]));
    $comment = $this->c['shoes'];

    expect($vector($comment->id))->toContain("'shoe'");

    app(WorkspaceContext::class)->run($this->workspace->id, fn () => Comment::query()->findOrFail($comment->id)->update(['masked_text' => 'Umbrella broke at once.']));
    expect($vector($comment->id))->toContain("'umbrella'")->not->toContain("'shoe'");

    // A write that names the vector is overruled by the database.
    app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::update("update comments set search_vector = to_tsvector('english', 'smuggled') where id = ?", [$comment->id]));
    expect($vector($comment->id))->toContain("'umbrella'")->not->toContain('smuggl');

    expect(array_column(call($this->owner->token, 'GET', "{$this->base}?q=umbrella")->json('data'), 'id'))->toBe([$comment->id]);
});

it('matches nothing for a source or an import of another workspace, listed or searched', function () {
    $other = actor(Role::Owner);
    $theirSource = sourceIn($other->workspace, 'Theirs');
    $theirImport = importFile($other, $theirSource, "comment\nlate\n");

    foreach (["source={$theirSource->id}", "import={$theirImport}"] as $query) {
        foreach (['', '&q=late'] as $search) {
            $answer = call($this->owner->token, 'GET', "{$this->base}?{$query}{$search}")->assertOk();
            expect($answer->json('data'))->toBe([], $query.$search)
                ->and($answer->json('meta.total'))->toBe(0);
        }
    }
});

it('filters by a label column named like a number, and refuses a label filter without a column', function () {
    $numbered = commentIn($this->workspace, $this->web, 'Numbered columns.', [], ['labels' => ['0' => 'zero', 'product' => 'Shoes']]);

    expect(array_column(call($this->owner->token, 'GET', "{$this->base}?label[0]=zero&label[product]=Shoes")->assertOk()->json('data'), 'id'))->toBe([$numbered->id]);

    call($this->owner->token, 'GET', "{$this->base}?label[]=secret-value")->assertUnprocessable()->assertJsonValidationErrors(['label']);
});

it('refuses a search cursor that points before the first match', function () {
    $forged = (new Cursor(['rank' => -3, '_pointsToNextItems' => true]))->encode();

    call($this->owner->token, 'GET', "{$this->base}?q=late&cursor=".urlencode($forged))->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
});

it('lists the plain list for empty search words', function () {
    $answer = call($this->owner->token, 'GET', "{$this->base}?q=&source=")->assertOk();

    expect($answer->json('meta.total'))->toBe(5)
        ->and($answer->json('meta.search'))->toBeNull();
});

it('says when a search reached the package\'s limit of matches', function () {
    // Under half of the scope, so the word is not dropped as too common, and short, so each match clears the floor.
    foreach (range(1, 100) as $n) {
        commentIn($this->workspace, $this->mail, 'Umbrella.');
    }
    foreach (range(1, 110) as $n) {
        commentIn($this->workspace, $this->mail, 'Rain.');
    }

    $answer = call($this->owner->token, 'GET', "{$this->base}?q=umbrella&per_page=200")->assertOk();

    expect($answer->json('meta.search.limited'))->toBeTrue()
        ->and($answer->json('meta.total'))->toBe(100)
        ->and($answer->json('data'))->toHaveCount(100);
});

it('answers 503 when a search fails, runs out of time or is not set up, and the plain list still works', function () {
    // A recorder that fails as the database would, with a SQLSTATE; the package reports the code alone.
    $failWith = function (string $state): void {
        app()->instance(SearchRecorder::class, new class($state) implements SearchRecorder
        {
            public function __construct(private readonly string $state) {}

            public function record(SearchRecord $record): void
            {
                // The driver gives the SQLSTATE as the code, a string, which the base constructor cannot.
                $failure = new class($this->state) extends PDOException
                {
                    public function __construct(string $state)
                    {
                        parent::__construct('the record could not be written');
                        $this->code = $state;
                    }
                };

                throw $failure;
            }
        });
        app()->forgetInstance(Retriever::class);
    };

    $failWith('08006');
    call($this->owner->token, 'GET', "{$this->base}?q=parcel")->assertStatus(503)->assertExactJson(['message' => 'The search could not be run. Try again.']);

    // 57014 is the statement timeout.
    $failWith('57014');
    call($this->owner->token, 'GET', "{$this->base}?q=parcel")->assertStatus(503)->assertExactJson(['message' => 'The search took too long. Narrow the filter and try again.']);

    app()->forgetInstance(SearchRecorder::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(Settings::class);
    config(['retrieval.query_digest' => true, 'retrieval.query_digest_key' => null]);

    call($this->owner->token, 'GET', "{$this->base}?q=parcel")->assertStatus(503)->assertExactJson(['message' => 'Search is not set up correctly.']);
    call($this->owner->token, 'GET', $this->base)->assertOk()->assertJsonPath('meta.total', 5);
});

it('gives the application no right to call the trigger function itself', function () {
    expect(DB::scalar("select has_function_privilege('comments_fill_search_vector()', 'execute')"))->toBeFalse();
});
