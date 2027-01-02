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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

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

/**
 * Label filters as the API takes them: each column and value as a name and value pair.
 *
 * @param  array<array-key, string>  $labels  column to value
 */
function labelQuery(array $labels): string
{
    $parts = [];
    foreach (array_keys($labels) as $n => $column) {
        $parts[] = "label[{$n}][name]=".rawurlencode((string) $column).'&'."label[{$n}][value]=".rawurlencode($labels[$column]);
    }

    return implode('&', $parts);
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

it('loads no span\'s original pair, neither through the comments\' relation nor for one comment\'s answer', function () {
    $loaded = app(WorkspaceContext::class)->run($this->workspace->id, fn (): Comment => Comment::query()->findOrFail($this->c['parcel']->id)->load('spans'));

    expect($loaded->spans)->toHaveCount(1)
        ->and(array_keys($loaded->spans[0]->getAttributes()))->toBe(['comment_id', 'masked_start', 'masked_end', 'label']);

    // The answer reads spans through that relation, not with a query of its own.
    $spanQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$spanQueries): void {
        if (str_contains($query->sql, 'mask_spans')) {
            $spanQueries[] = $query->sql;
        }
    });
    call($this->viewer->token, 'GET', "{$this->base}/{$this->c['parcel']->id}")->assertOk();

    expect($spanQueries)->not->toBe([])
        ->and(array_filter($spanQueries, fn (string $sql): bool => str_contains($sql, 'original_') || preg_match('/(^|[\s,])("?\w+"?\.)?\*/', $sql) === 1))->toBe([]);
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
    'a label value' => fn () => [labelQuery(['product' => 'Shoes']), ['parcel', 'shoes']],
    'two label values' => fn () => [labelQuery(['product' => 'Shoes', 'channel' => 'web']), ['parcel']],
    'a label value nobody has' => fn () => [labelQuery(['product' => 'Hats']), []],
    // Any canonical index names a pair, as the web page reads it too.
    'a label filter at index 100' => ['label[100][name]=product&label[100][value]=Bags', ['depot']],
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
    'a label value' => fn () => [labelQuery(['product' => 'Bags']), ['depot']],
    'an import and a label value' => fn () => ['import='.$this->import.'&'.labelQuery(['channel' => 'web']), ['parcel']],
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
    'six label filters' => fn () => [labelQuery(['a' => '1', 'b' => '1', 'c' => '1', 'd' => '1', 'e' => '1', 'secret-column' => 'secret-value']), 'label'],
    'a label without a column' => ['label=secret-value', 'label'],
    'a label in the old form' => ['label[secret-column]=secret-value', 'label'],
    'a label column too long' => fn () => [labelQuery([str_repeat('x', 65) => 'secret-value']), 'label'],
    'a label column with a control character' => ['label[0][name]=secret%0Acolumn&label[0][value]=secret-value', 'label'],
    'a label with two values' => ['label[0][name]=secret-column&label[0][value][]=secret-value', 'label'],
    'a label filter without a column' => ['label[0][value]=secret-value', 'label'],
    'a label filter with a field more' => ['label[0][name]=secret-column&label[0][value]=secret-value&label[0][other]=x', 'label'],
    'one column twice' => ['label[0][name]=secret-column&label[0][value]=secret-value&label[1][name]=secret-column&label[1][value]=x', 'label'],
    // The web reads both spellings as one index; the API refuses the second, so the two never differ.
    'one index spelt twice' => ['label[0][name]=secret-column&label[0][value]=secret-value&label[00][name]=other&label[00][value]=x', 'label'],
    'an index with a leading zero' => ['label[01][name]=secret-column&label[01][value]=secret-value', 'label'],
    'an index past the integer range' => ['label[9223372036854775808][name]=secret-column&label[9223372036854775808][value]=secret-value', 'label'],
    'a negative index' => ['label[-1][name]=secret-column&label[-1][value]=secret-value', 'label'],
    'an index that is no number' => ['label[x][name]=secret-column&label[x][value]=secret-value', 'label'],
    // Read as sent: no trimming takes the NUL off before the value is validated.
    'a label value ending in a NUL' => ['label[0][name]=secret-column&label[0][value]=secret-value%00', 'label'],
    'search words ending in a NUL' => ['q=late%00', 'q'],
    'search words that are no UTF-8' => ['q=late%FF', 'q'],
    // Refused before the shortcut that runs no search for labels no comment carries.
    'search words with a NUL and labels nobody has' => fn () => ['q=la%00te&'.labelQuery(['product' => 'Hats']), 'q'],
    // The import would refuse these as text, and the database could not compare them.
    'a label value with a NUL' => ['label[0][name]=secret-column&label[0][value]=secret%00value', 'label'],
    'a label value that is no UTF-8' => ['label[0][name]=secret-column&label[0][value]=secret%FFvalue', 'label'],
    'a label column with a NUL' => ['label[0][name]=secret%00column&label[0][value]=secret-value', 'label'],
    'a label value with a NUL, searched' => ['q=late&label[0][name]=secret-column&label[0][value]=secret%00value', 'label'],
    'search words too long' => ['q='.str_repeat('a', 1001), 'q'],
    // Counted as sent: the spaces are not trimmed off before the length is checked.
    'search words too long with leading spaces' => ['q='.str_repeat('%20', 997).'late', 'q'],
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

it('filters by any label column, also one named like a number or holding a bracket, listed and searched', function () {
    $numbered = commentIn($this->workspace, $this->web, 'Numbered columns, late.', [], ['labels' => ['0' => 'zero']]);
    $bracket = commentIn($this->workspace, $this->web, 'Bracketed columns, late.', [], ['labels' => ['a]b' => 'odd', 'a' => 'odd']]);

    foreach (['', '&q=late'] as $search) {
        expect(array_column(call($this->owner->token, 'GET', "{$this->base}?".labelQuery(['0' => 'zero']).$search)->assertOk()->json('data'), 'id'))->toBe([$numbered->id])
            ->and(array_column(call($this->owner->token, 'GET', "{$this->base}?".labelQuery(['a]b' => 'odd']).$search)->assertOk()->json('data'), 'id'))->toBe([$bracket->id]);
    }

    // Stored and answered as an object, also when the only column is named like a number.
    $answer = call($this->owner->token, 'GET', "{$this->base}/{$numbered->id}")->assertOk();
    expect($answer->getContent())->toContain('"labels":{"0":"zero"}')
        ->and(app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::scalar('select labels::text from comments where id = ?', [$numbered->id])))->toBe('{"0": "zero"}')
        ->and(call($this->owner->token, 'GET', "{$this->base}/{$bracket->id}")->json('data.labels'))->toBe(['a' => 'odd', 'a]b' => 'odd']);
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
    call($this->owner->token, 'GET', "{$this->base}?q=parcel")->assertStatus(503)->assertHeader('Retry-After', '5')->assertExactJson(['message' => 'The search could not be run. Try again.']);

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

it('answers 503 with Retry-After on every search path when a search setting is invalid, as RETRIEVAL_TIMEOUT_MS=0 is', function () {
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(Settings::class);
    // What config/retrieval.php reads from RETRIEVAL_TIMEOUT_MS=0.
    config(['retrieval.timeout_ms' => 0]);

    foreach (['q=late', 'q=late&label[0][name]=product&label[0][value]=Bags', 'q=late&cursor=not-one', 'q=late&source=1&per_page=5'] as $query) {
        call($this->owner->token, 'GET', "{$this->base}?{$query}")
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertExactJson(['message' => 'Search is not set up correctly.']);
    }
    call($this->owner->token, 'GET', $this->base)->assertOk()->assertJsonPath('meta.total', 5);
});

it('answers 503 with Retry-After when digests are on without a key, also for labels nobody has and for a real search cursor', function () {
    $cursor = urlencode(call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->assertOk()->json('meta.next_cursor'));
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(Settings::class);
    config(['retrieval.query_digest' => true, 'retrieval.query_digest_key' => null]);

    foreach (['q=late', 'q=late&'.labelQuery(['product' => 'Hats']), "q=late&per_page=1&cursor={$cursor}"] as $query) {
        call($this->owner->token, 'GET', "{$this->base}?{$query}")
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertExactJson(['message' => 'Search is not set up correctly.']);
    }
    // Blank words run no search, so they need no key.
    call($this->owner->token, 'GET', "{$this->base}?q=%20%20%20")->assertOk()->assertJsonPath('meta.total', 5);
});

it('reads each key of the query string once, as sent, and refuses a repeated one on its field', function (string $query, string $field) {
    $answer = call($this->owner->token, 'GET', "{$this->base}?{$query}")->assertUnprocessable();

    expect(array_keys($answer->json('errors')))->toBe([$field])
        ->and($answer->getContent())->not->toContain('secret-column', 'secret-value');
})->with([
    'words twice' => ['q=late&q=parcel', 'q'],
    'empty words, then words' => ['q=&q=late', 'q'],
    'a source twice' => ['source=1&source=1', 'source'],
    'a cursor twice' => ['q=late&cursor=a&cursor=b', 'cursor'],
    'a page size twice' => ['per_page=1&per_page=2', 'per_page'],
    'words as a list' => ['q[]=late', 'q'],
    'a rating as a list' => ['rating[0]=1', 'rating'],
    'a language that is no UTF-8' => ['language=e%FF', 'language'],
    'a label value twice' => ['label[0][name]=secret-column&label[0][value]=secret-value&label[0][value]=other', 'label'],
    'a label name twice' => ['label[0][name]=secret-column&label[0][name]=other&label[0][value]=secret-value', 'label'],
    // PHP would number an empty index itself and join it to the pair at 0.
    'an empty label index' => ['label[][name]=secret-column&label[0][value]=secret-value', 'label'],
    'a label key in another spelling' => ['label[0][name][x]=secret-column&label[0][value]=secret-value', 'label'],
    'a label column that is no UTF-8' => ['label[0][name]=secret%FFcolumn&label[0][value]=secret-value', 'label'],
]);

it('answers a refusal with the fields it refused and their messages, and nothing of the query', function () {
    $sent = "q=numbatwords&source={$this->web->id}&".labelQuery(['channel' => 'numbatlabel']);
    foreach (["{$sent}&language=en!", "{$sent}&q=again", "{$sent}&cursor=not-one", "{$sent}&from=2026-12-02&to=2026-12-01"] as $query) {
        $answer = call($this->owner->token, 'GET', "{$this->base}?{$query}")->assertUnprocessable();
        expect(array_keys($answer->json()))->toBe(['message', 'errors'], $query)
            ->and($answer->getContent())->not->toContain('numbat');
    }
});

it('refuses a filter as a 422, never a 500, when a search setting is invalid, and still answers 503 for a search', function () {
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(Settings::class);
    // What config/retrieval.php reads from RETRIEVAL_TIMEOUT_MS=0.
    config(['retrieval.timeout_ms' => 0]);
    $filter = "source={$this->web->id}&".labelQuery(['channel' => 'web']);

    foreach ([$filter, "q=late&{$filter}", "q=%20&{$filter}"] as $query) {
        $answer = call($this->owner->token, 'GET', "{$this->base}?{$query}&language=en!")->assertUnprocessable();
        expect($answer->json('errors'))->toHaveKeys(['language'])->toHaveCount(1);
    }
    // A label filter too is refused before the words' check reads the settings.
    $answer = call($this->owner->token, 'GET', "{$this->base}?q=late&label[0][name]=channel")->assertUnprocessable();
    expect(array_keys($answer->json('errors')))->toBe(['label']);
    call($this->owner->token, 'GET', "{$this->base}?q=late&{$filter}&language=en")
        ->assertStatus(503)
        ->assertHeader('Retry-After', '5')
        ->assertExactJson(['message' => 'Search is not set up correctly.']);
});

it('writes the words of a refused query to no log', function () {
    $path = storage_path('logs/test-'.bin2hex(random_bytes(6)).'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $path, 'logging.channels.single.level' => 'debug']);
    Log::forgetChannel('single');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });

    try {
        call($this->owner->token, 'GET', "{$this->base}?q=numbatwords&language=en!")->assertUnprocessable();
        call($this->owner->token, 'GET', "{$this->base}?q=numbatwords&cursor=not-one")->assertUnprocessable();
        $written = is_file($path) ? (string) file_get_contents($path) : '';
    } finally {
        @unlink($path);
    }

    expect($written)->not->toContain('numbatwords')
        ->and(implode("\n", $logged))->not->toContain('numbatwords');
});

it('answers with the query it applied: the filter, the words or none, the order and the next cursor', function () {
    $list = call($this->owner->token, 'GET', "{$this->base}?source=%20{$this->web->id}%20&from=2026-11-01&to=2026-11-30&rating=&per_page=1&workspace=9&other=x&"
        .'label%5B3%5D%5Bvalue%5D=Shoes&label%5B3%5D%5Bname%5D=product&'.labelQuery(['channel' => 'web']))->assertOk();
    expect($list->json('meta.query'))->toBe([
        'q' => null,
        'theme' => null,
        'theme_sentiment' => null,
        'source' => $this->web->id,
        'import' => null,
        'from' => '2026-11-01',
        'to' => '2026-11-30',
        'rating' => null,
        'language' => null,
        // In the order of their indices.
        'label' => [['name' => 'channel', 'value' => 'web'], ['name' => 'product', 'value' => 'Shoes']],
        'sort' => 'id',
        'cursor' => null,
    ]);

    $search = call($this->owner->token, 'GET', "{$this->base}?q=+Late+&per_page=1")->assertOk();
    expect($search->json('meta.query.q'))->toBe('Late')
        ->and($search->json('meta.query.sort'))->toBe('best_match')
        ->and($search->json('meta.query.cursor'))->toBe($search->json('meta.next_cursor'))
        ->and($search->json('meta.query.cursor'))->toBeString();

    // Blank words are no search: the list in id order, and the answer says so.
    $blank = call($this->owner->token, 'GET', "{$this->base}?q=%20%20%20")->assertOk();
    expect($blank->json('meta.query.q'))->toBeNull()
        ->and($blank->json('meta.query.sort'))->toBe('id')
        ->and($blank->json('meta.search'))->toBeNull()
        ->and($blank->json('meta.total'))->toBe(5);

    // A replacement character that was sent as one is words like any other.
    expect(call($this->owner->token, 'GET', "{$this->base}?q=%EF%BF%BD")->assertOk()->json('meta.query.q'))->toBe("\u{FFFD}");
});

it('gives the application no right to call the trigger function itself', function () {
    expect(DB::scalar("select has_function_privilege('comments_fill_search_vector()', 'execute')"))->toBeFalse();
});

it('searches inside the label filter: a word too common in the workspace is still found among the labelled comments', function () {
    // 15 of 25 comments hold the word, more than half, so a search of the whole workspace drops it.
    foreach (range(1, 14) as $n) {
        commentIn($this->workspace, $this->mail, 'Umbrella broke.');
    }
    $bags = commentIn($this->workspace, $this->mail, 'Umbrella broke.', [], ['labels' => ['product' => 'Bags']]);
    foreach (range(1, 5) as $n) {
        commentIn($this->workspace, $this->mail, 'Rain.');
    }

    $wide = call($this->owner->token, 'GET', "{$this->base}?q=umbrella")->assertOk();
    expect($wide->json('data'))->toBe([])
        ->and($wide->json('meta.search.outcome'))->toBe('empty_query');

    // Among the two comments labelled Bags the word is rare, and the one that holds it is found.
    $narrow = call($this->owner->token, 'GET', "{$this->base}?q=umbrella&".labelQuery(['product' => 'Bags']))->assertOk();
    expect(array_column($narrow->json('data'), 'id'))->toBe([$bags->id])
        ->and($narrow->json('meta.total'))->toBe(1)
        ->and($narrow->json('meta.search.outcome'))->toBe('hits');

    // The package searched the labelled comments only: their ids are in its record.
    $scope = app(WorkspaceContext::class)->run($this->workspace->id, fn () => json_decode(DB::table('retrieval_searches')->where('id', $narrow->json('meta.search.id'))->value('scope'), true));
    expect($scope['filters'])->toEqual([['column' => 'id', 'operator' => 'in', 'value' => [$this->c['depot']->id, $bags->id]]]);
});

it('finds a match of an import or a label that the whole workspace ranks below its best 100', function () {
    foreach (range(1, 100) as $n) {
        commentIn($this->workspace, $this->mail, 'Umbrella.');
    }
    foreach (range(1, 130) as $n) {
        commentIn($this->workspace, $this->mail, 'Rain.');
    }
    // The same text and so the same score, with a later id: the ranking puts it after the hundred.
    $import = importFile($this->owner, $this->web, "comment\numbrella\n");
    $key = app(WorkspaceContext::class)->run($this->workspace->id, function () use ($import): string {
        $row = ImportRow::query()->where('import_id', $import)->sole();
        $row->update(['status' => RowStatus::Stored]);

        return $row->dedup_key;
    });
    $late = commentIn($this->workspace, $this->web, 'Umbrella.', [], ['dedup_key' => $key, 'labels' => ['product' => 'Umbrellas']]);

    $wide = call($this->owner->token, 'GET', "{$this->base}?q=umbrella&per_page=200")->assertOk();
    expect($wide->json('meta.search.limited'))->toBeTrue()
        ->and(array_column($wide->json('data'), 'id'))->toHaveCount(100)->not->toContain($late->id);

    foreach (["import={$import}", labelQuery(['product' => 'Umbrellas']), "import={$import}&".labelQuery(['product' => 'Umbrellas'])] as $filter) {
        $answer = call($this->owner->token, 'GET', "{$this->base}?q=umbrella&{$filter}")->assertOk();
        expect(array_column($answer->json('data'), 'id'))->toBe([$late->id], $filter)
            ->and($answer->json('meta.total'))->toBe(1)
            ->and($answer->json('data.0.import_id'))->toBe($import);
    }
});

it('refuses a search whose label filters leave more comments than the package can look through, naming the limit', function () {
    foreach (range(1, 101) as $n) {
        commentIn($this->workspace, $this->mail, 'Umbrella.', [], ['labels' => ['product' => 'Bulk']]);
    }

    $refused = call($this->owner->token, 'GET', "{$this->base}?q=umbrella&".labelQuery(['product' => 'Bulk']))->assertUnprocessable()->assertJsonValidationErrors(['label']);
    expect($refused->json('errors.label.0'))->toContain('at most 100 comments');

    // The list itself has no such limit, and another filter brings the search within it.
    expect(call($this->owner->token, 'GET', "{$this->base}?".labelQuery(['product' => 'Bulk']))->assertOk()->json('meta.total'))->toBe(101);
    call($this->owner->token, 'GET', "{$this->base}?q=umbrella&source={$this->web->id}&".labelQuery(['product' => 'Bulk']))->assertOk()->assertJsonPath('meta.total', 0);
});

it('runs no search when the label filters leave no comment, and says there is no match', function () {
    $answer = call($this->owner->token, 'GET', "{$this->base}?q=late&".labelQuery(['product' => 'Hats']))->assertOk();

    expect($answer->json('data'))->toBe([])
        ->and($answer->json('meta.total'))->toBe(0)
        ->and($answer->json('meta.search.outcome'))->toBe('no_match')
        ->and($answer->json('meta.search.id'))->toBeNull()
        ->and(app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::table('retrieval_searches')->count()))->toBe(0);
});

it('stores a typed language with a search only when a comment of the workspace already has it', function () {
    $other = actor(Role::Owner);
    commentIn($other->workspace, sourceIn($other->workspace), 'Late over there.', [], ['language' => 'typed-elsewhere']);

    foreach (['typed-nowhere', 'typed-elsewhere'] as $typed) {
        foreach (['', '&'.labelQuery(['product' => 'Bags'])] as $labels) {
            $answer = call($this->owner->token, 'GET', "{$this->base}?q=late&language={$typed}{$labels}")->assertOk();

            expect($answer->json('data'))->toBe([])
                ->and($answer->json('meta.total'))->toBe(0)
                ->and($answer->json('meta.search.outcome'))->toBe('no_match')
                ->and($answer->json('meta.search.id'))->toBeNull();
        }
    }
    call($this->owner->token, 'GET', "{$this->base}?q=late&language=en")->assertOk()->assertJsonPath('meta.total', 2);
    // French is stored, though on no comment rated 1: the search runs and is recorded.
    call($this->owner->token, 'GET', "{$this->base}?q=late&language=fr&rating=1")->assertOk()->assertJsonPath('meta.total', 0);

    app(WorkspaceContext::class)->run($this->workspace->id, function (): void {
        // Two records, of the languages that are stored: the control that the records are read below.
        $recorded = DB::table('retrieval_searches')->pluck('scope')
            ->map(fn (string $scope): string => array_column(json_decode($scope, true)['filters'], 'value', 'column')['language'])->sort()->values()->all();
        expect($recorded)->toBe(['en', 'fr']);

        $stored = storedEverywhere();
        expect($stored)->toContain('"corpus":"comments"')
            ->and(str_contains($stored, 'typed-nowhere'))->toBeFalse()
            // The other workspace's own comment holds it, and nothing else does.
            ->and(substr_count($stored, 'typed-elsewhere'))->toBe(1);
    });
});

it('pages a search through its own hits: a hit whose source is deleted leaves its place, and nothing moves or repeats', function () {
    $first = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->assertOk();
    $firstHit = $first->json('data.0');
    $secondId = ($this->id)('parcel', 'depot')[$firstHit['id'] === $this->c['parcel']->id ? 1 : 0];

    // The two hits are in different sources; the first one's goes, with its comments.
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$firstHit['source_id']}")->assertNoContent();

    $second = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&cursor=".urlencode($first->json('meta.next_cursor')))->assertOk();
    expect(array_column($second->json('data'), 'id'))->toBe([$secondId])
        ->and($second->json('meta.total'))->toBe(1)
        ->and($second->json('meta.next_cursor'))->toBeNull()
        ->and($second->json('meta.search.id'))->toBe($first->json('meta.search.id'));
});

it('binds a search cursor to its workspace and its filter', function () {
    $cursor = urlencode(call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->json('meta.next_cursor'));

    call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&cursor={$cursor}")->assertOk();
    foreach (['q=parcel', 'q=late&language=en', 'q=late&'.labelQuery(['product' => 'Bags'])] as $other) {
        call($this->owner->token, 'GET', "{$this->base}?{$other}&per_page=1&cursor={$cursor}")->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
    }

    // Another workspace with a search of the same words cannot follow it.
    $other = actor(Role::Owner);
    commentIn($other->workspace, sourceIn($other->workspace), 'Late twice, late again.');
    call($other->token, 'GET', "api/v1/workspaces/{$other->workspace->id}/comments?q=late&per_page=1&cursor={$cursor}")->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
});

it('reads a page and its count in one statement, also when the page is empty', function () {
    $first = call($this->owner->token, 'GET', "{$this->base}?source={$this->mail->id}&per_page=2")->assertOk();
    expect($first->json('meta.next_cursor'))->toBeNull();
    $past = (new Cursor(['id' => $this->c['french']->id, '_pointsToNextItems' => true]))->encode();

    foreach (["{$this->base}?source={$this->mail->id}&per_page=2&cursor=".urlencode($past), "{$this->base}?q=late&per_page=1"] as $uri) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = call($this->owner->token, 'GET', $uri)->assertOk();
        $counts = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, '"comments"')));
        DB::disableQueryLog();

        // The count over the comments is asked once, by the statement that reads the page.
        expect($counts)->toHaveCount(1, $uri)
            ->and($counts[0])->toContain('page_rows');
    }

    expect($answer->json('meta.total'))->toBe(2);
    expect(call($this->owner->token, 'GET', "{$this->base}?source={$this->mail->id}&per_page=2&cursor=".urlencode($past))->json())
        ->toMatchArray(['data' => []])
        ->and(call($this->owner->token, 'GET', "{$this->base}?source={$this->mail->id}&per_page=2&cursor=".urlencode($past))->json('meta.total'))->toBe(2);
});

it('reads a label name and value exactly as sent: a name with a leading space selects only that name', function () {
    $spaced = commentIn($this->workspace, $this->mail, 'Spaced column, late.', [], ['labels' => [' product' => 'Bags']]);

    foreach (['', '&q=late'] as $search) {
        expect(array_column(call($this->owner->token, 'GET', "{$this->base}?".labelQuery([' product' => 'Bags']).$search)->assertOk()->json('data'), 'id'))->toBe([$spaced->id], $search)
            ->and(array_column(call($this->owner->token, 'GET', "{$this->base}?".labelQuery(['product' => 'Bags']).$search)->assertOk()->json('data'), 'id'))->toBe(($this->id)('depot'), $search)
            ->and(call($this->owner->token, 'GET', "{$this->base}?".labelQuery(['product' => 'Bags ']).$search)->assertOk()->json('data'))->toBe([], $search);
    }
});

it('refuses search words that are no text before it reads a cursor, naming the words only', function () {
    $cursor = urlencode(call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->assertOk()->json('meta.next_cursor'));

    foreach (['%FF', 'la%00te', 'late%00'] as $words) {
        $answer = call($this->owner->token, 'GET', "{$this->base}?q={$words}&per_page=1&cursor={$cursor}")->assertUnprocessable();
        expect(array_keys($answer->json('errors')))->toBe(['q'], $words);
    }
    // No search ran for any of them.
    expect(app(WorkspaceContext::class)->run($this->workspace->id, fn () => DB::table('retrieval_searches')->count()))->toBe(1);
});

it('keeps a search cursor valid for the same label filters in another order, also with names that read as one number', function () {
    foreach (range(1, 2) as $n) {
        commentIn($this->workspace, $this->mail, 'Late in the west.', [], ['labels' => ['01' => 'west', '1' => 'west']]);
    }
    $ordered = labelQuery(['01' => 'west', '1' => 'west']);
    $swapped = 'label[0][name]=1&label[0][value]=west&label[1][name]=01&label[1][value]=west';

    foreach ([[$ordered, $swapped], [$swapped, $ordered]] as [$first, $then]) {
        $page = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&{$first}")->assertOk();
        expect($page->json('meta.total'))->toBe(2);
        $next = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&{$then}&cursor=".urlencode($page->json('meta.next_cursor')))->assertOk();
        expect($next->json('data'))->toHaveCount(1)
            ->and($next->json('data.0.id'))->not->toBe($page->json('data.0.id'));
    }
});

it('gives a comment the first import that stored its row, in the list, the search and the answer alike', function () {
    // A later import with a stored row of the same key, as a restored database could hold.
    $later = importFile($this->owner, $this->web, "comment\nthird\n");
    app(WorkspaceContext::class)->run($this->workspace->id, fn () => ImportRow::query()->where('import_id', $later)->sole()
        ->update(['dedup_key' => $this->c['parcel']->dedup_key, 'status' => RowStatus::Stored]));

    foreach (['', '&q=late'] as $search) {
        expect(call($this->owner->token, 'GET', "{$this->base}?import={$later}{$search}")->assertOk()->json('data'))->toBe([], $search)
            ->and(array_column(call($this->owner->token, 'GET', "{$this->base}?import={$this->import}{$search}")->assertOk()->json('data'), 'id'))
            ->toContain($this->c['parcel']->id);
    }
    expect(call($this->owner->token, 'GET', "{$this->base}/{$this->c['parcel']->id}")->json('data.import_id'))->toBe($this->import)
        ->and(call($this->owner->token, 'GET', "{$this->base}?q=late&import={$this->import}")->json('data.0.import_id'))->toBe($this->import);
});

it('pages a search past a slice that has gone: the page is empty, the total drops and the next cursor still leads on', function () {
    $third = commentIn($this->workspace, sourceIn($this->workspace, 'Phone notes'), 'Late, and late again.');

    $first = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1")->assertOk();
    expect($first->json('meta.total'))->toBe(3);
    $keys = app(WorkspaceContext::class)->run($this->workspace->id, fn (): array => array_map(
        fn (array $hit): int => (int) $hit['key'],
        json_decode((string) DB::table('retrieval_searches')->where('id', $first->json('meta.search.id'))->value('results'), true),
    ));
    expect($keys)->toEqualCanonicalizing([...($this->id)('parcel', 'depot'), $third->id]);

    // The second hit's source goes, with it.
    $secondSource = call($this->owner->token, 'GET', "{$this->base}/{$keys[1]}")->assertOk()->json('data.source_id');
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$secondSource}")->assertNoContent();

    $empty = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&cursor=".urlencode($first->json('meta.next_cursor')))->assertOk();
    expect($empty->json('data'))->toBe([])
        ->and($empty->json('meta.total'))->toBe(2)
        ->and($empty->json('meta.next_cursor'))->not->toBeNull();

    $last = call($this->owner->token, 'GET', "{$this->base}?q=late&per_page=1&cursor=".urlencode($empty->json('meta.next_cursor')))->assertOk();
    expect(array_column($last->json('data'), 'id'))->toBe([$keys[2]])
        ->and($last->json('meta.total'))->toBe(2)
        ->and($last->json('meta.next_cursor'))->toBeNull();
});
