<?php

use App\Enums\Role;
use App\Imports\DedupKeys;
use App\Imports\ImportProcessor;
use App\Imports\MappedRow;
use App\Jobs\ImportFileJob;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * The import job: one row per line and never its content, dedup keys that tell twins apart,
 * counts taken from the rows, batches, a run that is taken up after a crash, and the points
 * where an import stops.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";
    $this->counts = fn (int $import): array => call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk()->json('data.rows');
    $this->status = fn (int $import): string => importOf($this->editor, $import)->status->value;
    $this->work = fn (array $options = []): int => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0] + $options);
});

/**
 * A file built from a list of row kinds, with the figures a correct import must arrive at,
 * worked out here from the kinds alone.
 *
 * @param  list<string>  $kinds
 * @return array{string, array<int, array{string, string|null}>, array{read: int, new: int, duplicate: int, rejected: int}}
 */
function fileOf(array $kinds): array
{
    $lines = ['ticket,comment,when,stars,private'];
    $expected = [];
    $seenTickets = [];
    $line = 1;

    foreach ($kinds as $index => $kind) {
        $line++;
        $ticket = "T-{$index}";
        [$row, $status, $reason] = match ($kind) {
            'good' => ["{$ticket},Comment number {$index},2026-03-01,4,x", 'pending', null],
            'twin' => [',Great,,,x', 'pending', null],
            'repeat' => ['T-0,Said again with the same ticket,2026-03-01,4,x', 'duplicate', null],
            'quoted' => ["{$ticket},\"Two lines\nin one cell, with a comma\",2026-03-01,4,x", 'pending', null],
            'formula' => ["{$ticket},=SUM(A1:A9),2026-03-01,4,x", 'pending', null],
            'no text' => ["{$ticket},,2026-03-01,4,x", 'quarantined', 'missing_text'],
            'bad date' => ["{$ticket},Comment,01/03/2026,4,x", 'quarantined', 'invalid_date'],
            'bad rating' => ["{$ticket},Comment,2026-03-01,great,x", 'quarantined', 'invalid_rating'],
            'bad encoding' => ["{$ticket},Caf\xE9 was closed,2026-03-01,4,x", 'quarantined', 'invalid_encoding'],
            'long text' => ["{$ticket},".str_repeat('long ', 30).',2026-03-01,4,x', 'quarantined', 'text_too_long'],
            'long line' => ["{$ticket},Comment,2026-03-01,4,".str_repeat('x', 600), 'quarantined', 'line_too_long'],
            'short' => ["{$ticket},Comment", 'quarantined', 'malformed_row'],
        };

        if ($kind === 'repeat' && ! isset($seenTickets['T-0'])) {
            $status = 'pending';
        }

        if ($status !== 'quarantined' && $kind !== 'twin') {
            $seenTickets[$kind === 'repeat' ? 'T-0' : $ticket] = true;
        }

        $expected[$line] = [$status, $reason];
        $lines[] = $row;
        $line += substr_count($row, "\n");
    }

    $statuses = array_count_values(array_column($expected, 0));

    return [implode("\n", $lines)."\n", $expected, [
        'read' => count($kinds),
        'new' => $statuses['pending'] ?? 0,
        'duplicate' => $statuses['duplicate'] ?? 0,
        'rejected' => $statuses['quarantined'] ?? 0,
    ]];
}

const FULL_MAPPING = ['text' => 'comment', 'external_id' => 'ticket', 'date' => 'when', 'rating' => 'stars'];

it('writes one row per line with its status and reason, and counts that agree with figures worked out from the input', function () {
    config(['imports.max_line_bytes' => 500, 'imports.max_text_chars' => 100, 'imports.batch_rows' => 4]);
    [$content, $expected, $figures] = fileOf([
        'good', 'twin', 'no text', 'quoted', 'twin', 'repeat', 'bad date', 'good', 'bad rating', 'formula',
        'bad encoding', 'twin', 'long text', 'good', 'long line', 'short', 'repeat', 'good',
    ]);

    $import = importFile($this->editor, $this->source, $content, FULL_MAPPING);

    expect($figures)->toBe(['read' => 18, 'new' => 9, 'duplicate' => 2, 'rejected' => 7])
        ->and(rowsOf($import))->toBe($expected)
        ->and(($this->counts)($import))->toBe($figures)
        ->and(($this->status)($import))->toBe('parsed');

    // The counts on the import are the rows, counted: nothing was added up along the way.
    $rows = everywhere('import_rows')->where('import_id', $import)->get();
    expect($rows->count())->toBe($figures['read'])
        ->and($rows->where('status', 'pending')->count())->toBe($figures['new'])
        ->and($rows->where('status', 'duplicate')->count())->toBe($figures['duplicate'])
        ->and($rows->where('status', 'quarantined')->count())->toBe($figures['rejected'])
        // A row that could be read has a key; one that could not has a reason instead.
        ->and($rows->where('status', 'quarantined')->every(fn (object $row): bool => $row->dedup_key === null && $row->reason !== null))->toBeTrue()
        ->and($rows->where('status', '!=', 'quarantined')->every(fn (object $row): bool => preg_match('/^[0-9a-f]{64}$/', $row->dedup_key) === 1 && $row->reason === null))->toBeTrue();
});

it('keeps three identical answers as three, and adds nothing when the same rows come again', function () {
    $content = "comment\nGreat\nGreat\nGreat\n";

    $first = importFile($this->editor, $this->source, $content);

    expect(rowsOf($first))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(everywhere('import_rows')->where('import_id', $first)->pluck('dedup_key')->unique()->count())->toBe(3)
        ->and(($this->counts)($first))->toBe(['read' => 3, 'new' => 3, 'duplicate' => 0, 'rejected' => 0]);

    // The same file is answered with the first import; once its rows are stored, the same rows in another file are all seen before.
    upload($this->editor, $this->source, $content)->assertOk()->assertJsonPath('data.id', $first);
    stubBridge();
    maskImport($this->editor->workspace->id, $first);
    $second = importFile($this->editor, $this->source, $content."\n", name: 'again.csv');

    expect(($this->counts)($second))->toBe(['read' => 3, 'new' => 0, 'duplicate' => 3, 'rejected' => 0])
        // Nothing is left to mask, so that import is finished and its upload gone.
        ->and(($this->status)($second))->toBe('finished')
        ->and(importOf($this->editor, $second)->stored_name)->toBeNull();

    // A fourth identical answer in a later file is a new one; the first three are not.
    $third = importFile($this->editor, $this->source, $content."Great\n", name: 'four.csv');

    expect(rowsOf($third))->toBe([2 => ['duplicate', null], 3 => ['duplicate', null], 4 => ['duplicate', null], 5 => ['pending', null]])
        ->and(everywhere('import_rows')->whereIn('status', ['pending', 'stored'])->count())->toBe(4);
});

it('uses exactly the documented inputs for a dedup key', function () {
    $content = "ticket,comment,when,stars,product,private\n"
        ."T-9,With a ticket,2026-03-01,4,Parcel,x\n"
        .",Dated,2026-03-01T10:00:00+02:00,5,Parcel,x\n"
        .",Plain,,,Letter,x\n"
        .",Plain,,,Letter,y\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'date' => 'when', 'rating' => 'stars', 'labels' => ['product']];

    $import = importFile($this->editor, $this->source, $content, $mapping);
    $stored = everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('dedup_key')->all();

    // Worked out here from the documented recipe, with no code of the product but the key itself.
    $workspace = $this->editor->workspace->id;
    $key = hash_hmac('sha256', "workspace:{$workspace}", config('imports.dedup_key'), true);
    $hash = fn (array $parts): string => hash_hmac('sha256', json_encode(['v1', $workspace, $this->source->id, ...$parts], JSON_UNESCAPED_UNICODE), $key);
    $plain = ['row', 'Plain', null, null, null, ['product' => 'Letter']];

    expect($stored)->toBe([
        $hash(['id', 'T-9']),
        // Dated or not, a row without an id carries its place among its twins.
        $hash(['row', 'Dated', '2026-03-01T08:00:00Z', 5, null, ['product' => 'Parcel'], 1]),
        $hash([...$plain, 1]),
        // The unmapped column differs and is not part of the key: this is the second of two twins.
        $hash([...$plain, 2]),
    ]);
});

it('counts a row as seen when a stored comment already has its key', function () {
    $key = app(WorkspaceContext::class)->run($this->editor->workspace->id, function (): string {
        $key = (new DedupKeys($this->editor->workspace->id, $this->source->id))->for(new MappedRow(1, null, 'Stored before'));
        DB::table('comments')->insert(['workspace_id' => $this->editor->workspace->id, 'source_id' => $this->source->id, 'masked_text' => 'Stored before', 'dedup_key' => $key]);

        return $key;
    });

    $import = importFile($this->editor, $this->source, "comment\nStored before\nNever seen\n");

    expect(rowsOf($import))->toBe([2 => ['duplicate', null], 3 => ['pending', null]])
        ->and(everywhere('import_rows')->where('line_number', 2)->value('dedup_key'))->toBe($key);
});

it('does not count the rows of a failed import as seen', function () {
    $failed = importFile($this->editor, $this->source, "comment\nWorth keeping\n\"\"\n\"\"\n");

    expect(($this->status)($failed))->toBe('failed');

    $next = importFile($this->editor, $this->source, "comment\nWorth keeping\n", name: 'fixed.csv');

    expect(rowsOf($next))->toBe([2 => ['pending', null]]);
});

it('reads JSON in both forms with a key path for the text', function (string $content, array $expected) {
    $import = importFile($this->editor, $this->source, $content, ['text' => 'review.text', 'rating' => 'review.stars'], 'export.json');

    expect(rowsOf($import))->toBe($expected);
})->with([
    'an array, numbered by place' => [
        '[{"review": {"text": "Late again", "stars": 2}}, {"review": {"stars": 5}}, 7, {"review": {"text": "Fine", "stars": "many"}}, {"review": {"text": "Fine"}}]',
        [1 => ['pending', null], 2 => ['quarantined', 'missing_text'], 3 => ['quarantined', 'malformed_row'], 4 => ['quarantined', 'invalid_rating'], 5 => ['pending', null]],
    ],
    'one object per line, numbered by line' => [
        '{"review": {"text": "Late again", "stars": 2}}'."\n\n".'{"review": {"text": "Fine"}}'."\n".'{"review": '."\n",
        [1 => ['pending', null], 3 => ['pending', null], 4 => ['quarantined', 'malformed_row']],
    ],
]);

it('fails an import that is mostly bad once the whole file is read, and says why', function () {
    config(['imports.batch_rows' => 10, 'imports.failure_share' => 0.5]);
    // Six bad rows of ten: over the share, which is of the whole file.
    $rows = array_merge(array_fill(0, 6, '""'), array_fill(0, 4, 'fine'));
    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", $rows)."\n");

    $report = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('too_many_bad_rows')
        ->and($report->json('data.rows'))->toBe(['read' => 10, 'new' => 4, 'duplicate' => 0, 'rejected' => 6])
        ->and($report->json('data.finished_at'))->not->toBeNull()
        // The upload of a failed import stays for the clean-up, for a day at most.
        ->and(importOf($this->editor, $import)->stored_name)->not->toBeNull();
});

it('lets an import through whose share of bad rows is at the threshold, and fails a small one that is over it', function () {
    $atThreshold = importFile($this->editor, $this->source, "comment\nfine\n\"\"\n");
    $over = importFile($this->editor, $this->source, "comment\ngood\n\"\"\n\"\"\n", name: 'worse.csv');

    expect(($this->status)($atThreshold))->toBe('parsed')
        ->and(($this->status)($over))->toBe('failed')
        ->and(($this->counts)($over))->toBe(['read' => 3, 'new' => 1, 'duplicate' => 0, 'rejected' => 2]);
});

it('fails a file with more rows than the limit, after writing rows up to it', function () {
    config(['imports.max_rows' => 5, 'imports.batch_rows' => 2]);
    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", array_map(fn (int $n): string => "row {$n}", range(1, 9)))."\n");

    $report = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('too_many_rows')
        ->and($report->json('data.rows.read'))->toBe(5);
});

it('writes rows in batches, each in one transaction with the counts of the import', function () {
    config(['imports.batch_rows' => 3]);
    $inserts = 0;
    $marks = [];
    DB::listen(function (QueryExecuted $query) use (&$inserts, &$marks): void {
        if (str_starts_with($query->sql, 'insert into "import_rows"')) {
            $inserts++;
        } elseif (str_starts_with($query->sql, 'update "imports" set "rows_read"')) {
            $marks[] = $inserts;
        }
    });

    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", array_map(fn (int $n): string => "row {$n}", range(1, 8)))."\n");

    // Three batches: the counts are written after the third, the sixth and the eighth row.
    expect($marks)->toBe([3, 6, 8])
        ->and(($this->counts)($import))->toBe(['read' => 8, 'new' => 8, 'duplicate' => 0, 'rejected' => 0]);
});

it('takes a crashed run up where it stopped, without counting a row twice or losing the place of a twin', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 4]);
    // Twins on both sides of the crash, so the keys after it depend on the rows before it.
    $rows = ['Great', 'one', 'Great', 'two', 'three', 'Great', 'four', 'Great', 'five', 'six', 'Great'];
    $content = "comment\n".implode("\n", $rows)."\n";
    $import = importFile($this->editor, $this->source, $content);

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(($this->status)($import))->toBe('queued');

    // The worker dies while it writes the second batch, once.
    $inserts = 0;
    $crashed = false;
    DB::listen(function (QueryExecuted $query) use (&$inserts, &$crashed): void {
        if (! $crashed && str_starts_with($query->sql, 'insert into "import_rows"') && ++$inserts === 6) {
            $crashed = true;

            throw new RuntimeException('the worker lost its database');
        }
    });

    ($this->work)(['--once' => true, '--tries' => 3]);

    // The first batch is there, the second is not, and the job waits for its next attempt.
    expect($crashed)->toBeTrue()
        ->and(array_keys(rowsOf($import)))->toBe([2, 3, 4, 5])
        ->and(($this->counts)($import))->toBe(['read' => 4, 'new' => 4, 'duplicate' => 0, 'rejected' => 0])
        ->and(($this->status)($import))->toBe('running')
        ->and(DB::table('jobs')->count())->toBe(1);

    ($this->work)(['--tries' => 3]);

    expect(array_keys(rowsOf($import)))->toBe(range(2, 12))
        ->and(($this->counts)($import))->toBe(['read' => 11, 'new' => 11, 'duplicate' => 0, 'rejected' => 0])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // The keys are the ones an uninterrupted run makes: once stored, the same rows in another file are all seen before.
    stubBridge();
    maskImport($this->editor->workspace->id, $import);
    config(['queue.default' => 'sync']);
    $again = importFile($this->editor, $this->source, $content."\n", name: 'again.csv');

    expect(($this->counts)($again))->toBe(['read' => 11, 'new' => 0, 'duplicate' => 11, 'rejected' => 0]);
});

it('stops a second worker at its first batch, so no line is written twice', function () {
    config(['imports.batch_rows' => 3]);
    Bus::fake([ImportFileJob::class]);
    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", array_map(fn (int $n): string => "row {$n}", range(1, 10)))."\n");
    $processor = app(ImportProcessor::class);
    $context = app(WorkspaceContext::class);

    // While the first worker is still reading towards its first batch, a second one writes a batch and stops for the time being.
    $interleaved = false;
    DB::listen(function (QueryExecuted $query) use (&$interleaved, $processor, $import): void {
        if (! $interleaved && str_contains($query->sql, 'max("line_number")')) {
            $interleaved = true;
            expect($processor->run($import, deadline: 0.0))->toBe(ImportProcessor::MORE);
        }
    });

    $outcome = $context->run($this->editor->workspace->id, fn (): string => $processor->run($import, deadline: microtime(true) + 60));

    // The first worker found rows it had not written, and wrote none of its own.
    expect($interleaved)->toBeTrue()
        ->and($outcome)->toBe(ImportProcessor::DONE)
        ->and(array_keys(rowsOf($import)))->toBe([2, 3, 4])
        ->and(($this->status)($import))->toBe('running');

    // The run that is still entitled to the import finishes it: every line once.
    $context->run($this->editor->workspace->id, fn (): string => $processor->run($import, deadline: microtime(true) + 60));

    expect(array_keys(rowsOf($import)))->toBe(range(2, 11))
        ->and(($this->counts)($import))->toBe(['read' => 10, 'new' => 10, 'duplicate' => 0, 'rejected' => 0])
        ->and(($this->status)($import))->toBe('parsed');

    // A late delivery of the same job finds nothing to do.
    $context->run($this->editor->workspace->id, fn (): string => $processor->run($import, deadline: microtime(true) + 60));
    expect(everywhere('import_rows')->where('import_id', $import)->count())->toBe(10);
});

it('works for a bounded time, then queues the next run, which goes on after the last row', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 2, 'imports.job_seconds' => 0]);
    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", array_map(fn (int $n): string => "row {$n}", range(1, 5)))."\n");

    ($this->work)(['--once' => true]);

    // One batch, and a job for the rest; the payload is ids and nothing else.
    expect(array_keys(rowsOf($import)))->toBe([2, 3])
        ->and(DB::table('jobs')->count())->toBe(1);

    $payload = json_decode(DB::table('jobs')->value('payload'), true);
    $job = unserialize($payload['data']['command']);

    expect($payload['workspaceId'])->toBe($this->editor->workspace->id)
        ->and($payload['timeout'])->toBe(config('imports.job_timeout'))
        ->and($payload['maxTries'])->toBe(3)
        ->and($job)->toBeInstanceOf(ImportFileJob::class)
        ->and(get_object_vars($job))->toMatchArray(['workspaceId' => $this->editor->workspace->id, 'importId' => $import]);

    ($this->work)();

    expect(array_keys(rowsOf($import)))->toBe(range(2, 6))
        ->and(($this->status)($import))->toBe('parsed')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('has a time limit below the time after which the queue offers a job again', function () {
    expect(config('imports.job_seconds'))->toBeLessThan(config('imports.job_timeout'))
        ->and(config('imports.job_timeout'))->toBeLessThan(config('queue.connections.database.retry_after'))
        ->and((new ImportFileJob(1, 1))->timeout)->toBe(config('imports.job_timeout'));
});

it('runs in its workspace and reads nothing without one', function () {
    Bus::fake([ImportFileJob::class]);
    $import = importFile($this->editor, $this->source, "comment\nfine\n");
    $processor = app(ImportProcessor::class);

    // No workspace: the import is not found, and nothing is written.
    expect($processor->run($import, microtime(true) + 60))->toBe(ImportProcessor::DONE)
        ->and(everywhere('import_rows')->count())->toBe(0)
        ->and(($this->status)($import))->toBe('queued');

    // Another workspace: the same.
    $other = actor();
    app(WorkspaceContext::class)->run($other->workspace->id, fn () => $processor->run($import, microtime(true) + 60));

    expect(everywhere('import_rows')->count())->toBe(0)
        ->and(($this->status)($import))->toBe('queued');
});

it('fails the import, not the worker, when the upload is gone or was changed', function (string $what) {
    Bus::fake([ImportFileJob::class]);
    $import = importFile($this->editor, $this->source, "comment\nfine\n");
    $file = Storage::disk('uploads')->allFiles()[0];
    $what === 'gone' ? Storage::disk('uploads')->delete($file) : Storage::disk('uploads')->put($file, "comment\nswapped\n");

    app(WorkspaceContext::class)->run($this->editor->workspace->id, fn () => app(ImportProcessor::class)->run($import, microtime(true) + 60));

    $report = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('upload_missing')
        ->and(everywhere('import_rows')->count())->toBe(0);
})->with(['gone', 'changed']);

it('ends quietly when its source was deleted while it waited', function () {
    config(['queue.default' => 'database']);
    $import = importFile($this->editor, $this->source, "comment\nfine\n");

    call(actor(Role::Owner, $this->editor->workspace)->token, 'DELETE', "{$this->base}/sources/{$this->source->id}")->assertNoContent();
    ($this->work)();

    expect(everywhere('imports')->count())->toBe(0)
        ->and(everywhere('import_rows')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($import)->toBeInt();
});
