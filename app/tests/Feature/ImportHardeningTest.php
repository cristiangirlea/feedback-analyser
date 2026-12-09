<?php

use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Imports\FileFingerprint;
use App\Imports\ImportProcessor;
use App\Imports\UploadCleanup;
use App\Jobs\ImportFileJob;
use App\Models\Import;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * What a review of the upload path found, each as the sequence that showed it: text that could
 * become a column name, what an answer may say about a file, who may delete, how long an upload
 * may stay, and what two imports of one source do to each other.
 */

const A_COMMENT = 'My parcel never arrived and nobody answered the phone at all the two times I called';

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";
    $this->inWorkspace = fn (Closure $work): mixed => app(WorkspaceContext::class)->run($this->editor->workspace->id, $work);
    $this->report = fn (int $import) => call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();
    $this->work = fn (array $options = []): int => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0] + $options);
    $this->uploads = fn (): array => Storage::disk('uploads')->allFiles();
});

it('names the columns of a file without column names by position, and stores and shows nothing of its first row', function () {
    $content = A_COMMENT."\nStill waiting\n";

    $upload = upload($this->editor, $this->source, $content, hasHeader: false)->assertCreated()->assertJsonPath('data.has_header', false);
    $import = $upload->json('data.id');
    $preview = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertOk();

    expect(array_column($preview->json('data.columns'), 'name'))->toBe(['column_1'])
        ->and($preview->json('data.rows.0.line'))->toBe(1);

    $start = call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'column_1']])->assertStatus(202);
    $source = call($this->editor->token, 'GET', "{$this->base}/sources/{$this->source->id}")->assertOk();

    // The first row is a row like the second.
    expect(rowsOf($import))->toBe([1 => ['pending', null], 2 => ['pending', null]])
        ->and($source->json('data.column_mapping.text'))->toBe('column_1');

    foreach ([$upload, $preview, $start, $source, ($this->report)($import)] as $answer) {
        expect($answer->getContent())->not->toContain('parcel', 'Still waiting');
    }

    expect(json_encode([everywhere('sources')->get(), everywhere('imports')->get()]))->not->toContain('parcel', 'Still waiting');
});

it('refuses a file whose column names are too long or hold a control character, with a reason code and without repeating them', function (string $content, string $name) {
    $response = upload($this->editor, $this->source, $content, $name)->assertUnprocessable();

    expect($response->json('reason'))->toBe('column_name_invalid')
        ->and($response->getContent())->not->toContain('parcel', 'never arrived')
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(($this->uploads)())->toBe([]);
})->with([
    'a comment as a csv header' => [A_COMMENT."\nStill waiting\n", 'feedback.csv'],
    'a csv header with a control character' => ["My parcel\x07,stars\nfine,4\n", 'feedback.csv'],
    'a comment as a json property name' => ['[{"'.A_COMMENT.'": "Still waiting"}]', 'feedback.json'],
    'a comment as a json key path' => ['{"My parcel never arrived": {"and nobody answered the phone at all": {"twice": 1}}}'."\n", 'feedback.json'],
]);

it('accepts a column name of 64 characters and no more', function () {
    upload($this->editor, $this->source, str_repeat('n', 64).",b\n1,2\n")->assertCreated();
    upload($this->editor, $this->source, str_repeat('n', 65).",b\n1,2\n")->assertUnprocessable()->assertJsonPath('reason', 'column_name_invalid');
});

it('fails an import whose later rows carry a property name that cannot be a column name, without storing it', function () {
    config(['imports.preview_rows' => 2]);
    $content = '{"comment": "one"}'."\n".'{"comment": "two"}'."\n".'{"comment": "three", "'.A_COMMENT.'": 1}'."\n";

    $import = importFile($this->editor, $this->source, $content, name: 'feedback.json');
    $report = ($this->report)($import);

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('column_name_invalid')
        ->and($report->getContent())->not->toContain('parcel');
});

it('does not keep, show or log the name a client gave its file', function () {
    $viewer = actor(Role::Viewer, $this->editor->workspace);

    $upload = upload($this->editor, $this->source, "comment\nfine\n\"\"\n", A_COMMENT.'.csv')->assertCreated();
    $import = $upload->json('data.id');
    call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);

    $answers = [
        $upload,
        call($viewer->token, 'GET', "{$this->base}/imports/{$import}")->assertOk(),
        call($viewer->token, 'GET', "{$this->base}/imports/{$import}/rows")->assertOk(),
        call($viewer->token, 'GET', "{$this->base}/sources/{$this->source->id}/imports")->assertOk(),
    ];

    foreach ($answers as $answer) {
        expect($answer->getContent())->not->toContain('parcel');
    }

    // The report says when, what kind and how large instead.
    expect(array_keys($answers[1]->json('data')))->toBe(['id', 'source_id', 'format', 'size_bytes', 'has_header', 'status', 'failure', 'held', 'rows', 'created_at', 'finished_at'])
        ->and($answers[2]->json('data.0'))->toBe(['line' => 3, 'status' => 'quarantined', 'reason' => 'missing_text', 'skipped' => false])
        ->and(json_encode(everywhere('imports')->get()))->not->toContain('parcel')
        ->and(array_keys((array) everywhere('imports')->first()))->not->toContain('file_name');
});

it('refuses a mapping or a name with a control character before it reaches the database, without repeating it', function (Closure $request) {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (preg_match('/^(insert into|update) "(sources|imports)"/', $query->sql) === 1) {
            $queries[] = $query->sql;
        }
    });
    $import = upload($this->editor, $this->source, "comment\nfine\n")->json('data.id');
    $queries = [];

    $response = $request($this, $import);

    $response->assertUnprocessable();
    expect($response->getContent())->not->toContain('Private')
        // No statement was sent, so the database had nothing to complain about, or to log.
        ->and($queries)->toBe([]);
})->with([
    'a NUL in a mapped column, on a new source' => [fn ($t) => call($t->editor->token, 'POST', "{$t->base}/sources", ['name' => 'S', 'column_mapping' => ['text' => "Private\u{0000}feedback"]])],
    'a control character in a mapped column, on a change' => [fn ($t) => call($t->editor->token, 'PATCH', "{$t->base}/sources/{$t->source->id}", ['column_mapping' => ['text' => 'comment', 'rating' => "Private\u{0007}feedback"]])],
    'a NUL in a label column, at the start of an import' => [fn ($t, $import) => call($t->editor->token, 'POST', "{$t->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment', 'labels' => ["Private\u{0000}feedback"]]])],
    'a key of the client\'s own among the labels' => [fn ($t, $import) => call($t->editor->token, 'POST', "{$t->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment', 'labels' => ['Private feedback' => 123]]])],
    'a key of the client\'s own among the roles' => [fn ($t) => call($t->editor->token, 'POST', "{$t->base}/sources", ['name' => 'S', 'column_mapping' => ['text' => 'comment', 'Private feedback' => 'x']])],
    'a NUL in the name of a source' => [fn ($t) => call($t->editor->token, 'POST', "{$t->base}/sources", ['name' => "Private\u{0000}feedback"])],
    'a NUL in a new name' => [fn ($t) => call($t->editor->token, 'PATCH', "{$t->base}/sources/{$t->source->id}", ['name' => "Private\u{0000}feedback"])],
]);

it('names only fixed fields in a mapping error', function () {
    $import = upload($this->editor, $this->source, "comment\nfine\n")->json('data.id');
    $start = fn (array $mapping) => call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => $mapping])->assertUnprocessable();
    $allowed = ['column_mapping', 'column_mapping.text', 'column_mapping.external_id', 'column_mapping.date', 'column_mapping.rating', 'column_mapping.language', 'column_mapping.labels'];

    foreach ([
        ['labels' => ['Private feedback' => 123]],
        ['text' => 'comment', 'labels' => ['a' => 'b', 'c' => ['d']]],
        ['text' => ['Private feedback']],
        ['text' => 'comment', 'Private feedback' => 'x'],
        ['text' => 'comment', 'labels' => [str_repeat('x', 65)]],
        ['text' => 'comment', 'rating' => 7],
    ] as $mapping) {
        expect(array_diff(array_keys($start($mapping)->json('errors')), $allowed))->toBe([]);
    }
});

it('answers another workspace\'s import and source ids as missing for every role, on every route that takes one', function (Role $role) {
    $mine = actor($role);
    $theirs = actor(Role::Owner);
    $source = sourceIn($theirs->workspace);
    $import = upload($theirs, $source, "comment\nfine\n")->assertCreated()->json('data.id');
    $base = "api/v1/workspaces/{$mine->workspace->id}";
    $before = everywhere('imports')->pluck('status', 'id')->all();

    call($mine->token, 'GET', "{$base}/imports/{$import}")->assertNotFound();
    call($mine->token, 'GET', "{$base}/imports/{$import}/preview")->assertNotFound();
    call($mine->token, 'GET', "{$base}/imports/{$import}/rows")->assertNotFound();
    call($mine->token, 'POST', "{$base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertNotFound();
    call($mine->token, 'GET', "{$base}/sources/{$source->id}")->assertNotFound();
    call($mine->token, 'GET', "{$base}/sources/{$source->id}/imports")->assertNotFound();
    call($mine->token, 'PATCH', "{$base}/sources/{$source->id}", ['name' => 'Mine'])->assertNotFound();
    call($mine->token, 'DELETE', "{$base}/sources/{$source->id}")->assertNotFound();
    upload($mine, $source, "comment\nmine\n")->assertNotFound();

    expect(everywhere('imports')->pluck('status', 'id')->all())->toBe($before)
        // The caller's own source and the other's, both as they were.
        ->and(everywhere('sources')->pluck('name')->all())->toBe(['Reviews', 'Reviews'])
        ->and(($this->uploads)())->toHaveCount(1);
})->with([Role::Owner, Role::Editor, Role::Viewer]);

it('stores a fingerprint of a file that is keyed to its workspace and its source', function () {
    $content = "comment\nThe same file everywhere\n";
    $second = sourceIn($this->editor->workspace, 'Second');
    $elsewhere = actor(Role::Editor);

    upload($this->editor, $this->source, $content)->assertCreated();
    upload($this->editor, $second, $content)->assertCreated();
    upload($elsewhere, sourceIn($elsewhere->workspace), $content)->assertCreated();

    $stored = everywhere('imports')->pluck('file_hash')->all();

    // Three imports of one file share nothing, and none of them is the plain hash of the file.
    expect(array_unique($stored))->toHaveCount(3)
        ->and($stored)->each->toMatch('/^[0-9a-f]{64}$/')
        ->and($stored)->not->toContain(hash('sha256', $content));

    // The same file to the same source is still found again.
    upload($this->editor, $this->source, $content)->assertOk();
    expect(everywhere('imports')->count())->toBe(3);
});

it('fails only a file whose share of bad rows over the whole file is above the threshold', function () {
    config(['imports.batch_rows' => 50, 'imports.failure_share' => 0.5]);
    // The first batch is mostly bad; the file as a whole is not.
    $rows = [...array_fill(0, 26, '""'), ...array_map(fn (int $n): string => "good {$n}", range(1, 24)), ...array_map(fn (int $n): string => "later {$n}", range(1, 50))];

    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", $rows)."\n");
    $report = ($this->report)($import);

    expect($report->json('data.status'))->toBe('parsed')
        ->and($report->json('data.rows'))->toBe(['read' => 100, 'new' => 74, 'duplicate' => 0, 'rejected' => 26]);
});

it('stops early only once the share can no longer fall below the threshold, given the most rows a file may have', function () {
    config(['imports.batch_rows' => 4, 'imports.failure_share' => 0.5, 'imports.max_rows' => 20]);
    // Ten bad rows could still be half of twenty; the eleventh cannot.
    $rows = [...array_fill(0, 12, '""'), ...array_map(fn (int $n): string => "good {$n}", range(1, 8))];

    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", $rows)."\n");
    $report = ($this->report)($import);

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('too_many_bad_rows')
        ->and($report->json('data.rows.read'))->toBe(12);
});

it('keeps three identical dated rows as three, and adds nothing when they come again', function () {
    $content = "comment,when\nGreat,2026-03-01\nGreat,2026-03-01\nGreat,2026-03-01\n";
    $mapping = ['text' => 'comment', 'date' => 'when'];

    $first = importFile($this->editor, $this->source, $content, $mapping);

    expect(rowsOf($first))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]]);

    // Once they are stored, the same rows in another file are all seen before.
    stubBridge();
    maskImport($this->editor->workspace->id, $first);
    $second = importFile($this->editor, $this->source, $content."\n", $mapping, 'again.csv');

    expect(($this->report)($second)->json('data.rows'))->toBe(['read' => 3, 'new' => 0, 'duplicate' => 3, 'rejected' => 0]);
});

it('finishes an empty JSON array with zero rows, with a saved mapping, like a CSV file that has only its header', function (string $content, string $name) {
    ($this->inWorkspace)(fn () => $this->source->update(['column_mapping' => ['text' => 'comment']]));

    $import = upload($this->editor, $this->source, $content, $name)->assertCreated()->json('data.id');
    call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", [])->assertStatus(202);
    $report = ($this->report)($import);

    expect($report->json('data.status'))->toBe('finished')
        ->and($report->json('data.rows'))->toBe(['read' => 0, 'new' => 0, 'duplicate' => 0, 'rejected' => 0]);
})->with([
    'an empty array' => ['[]', 'feedback.json'],
    'an empty array with space around it' => [" [ \n ] \n", 'feedback.json'],
    'a header alone' => ["comment\n", 'feedback.csv'],
]);

it('refuses a JSON array that is not strictly one, with a reason code, and fails the import when the fault lies deeper in the file', function (string $content) {
    $refused = upload($this->editor, $this->source, $content, 'feedback.json')->assertUnprocessable();

    expect($refused->json('reason'))->toBe('invalid_json')
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(($this->uploads)())->toBe([]);

    // Looked at only as far as its first record, the file is taken; the job then finds the fault.
    config(['imports.preview_rows' => 1]);
    $import = importFile($this->editor, $this->source, $content, name: 'feedback.json');
    $report = ($this->report)($import);

    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('invalid_json');
})->with([
    'a skipped element' => ['[{"comment":"first"},,{"comment":"second"}]'],
    'something after the closing bracket' => ['[{"comment":"first"},{"comment":"second"}] trailing'],
    'a comma before the closing bracket' => ['[{"comment":"first"},{"comment":"second"},]'],
    'no closing bracket' => ['[{"comment":"first"},{"comment":"second"}'],
]);

it('stops the preview after a bounded number of records, usable or not', function () {
    config(['imports.preview_rows' => 3]);
    // Five records that cannot be read, then one that could tell of another column.
    $content = "comment\n".str_repeat("a,b,c\n", 5)."fine\n";
    $json = str_repeat("not json\n", 5).'{"late": "x"}'."\n";

    $csv = upload($this->editor, $this->source, $content)->json('data.id');
    $lines = upload($this->editor, $this->source, '{"comment": "x"}'."\n".$json, 'feedback.json')->json('data.id');

    $first = call($this->editor->token, 'GET', "{$this->base}/imports/{$csv}/preview")->assertOk();
    $second = call($this->editor->token, 'GET', "{$this->base}/imports/{$lines}/preview")->assertOk();

    expect($first->json('data.rows'))->toBe([])
        ->and($first->json('data.records_read'))->toBe(3)
        ->and(array_column($second->json('data.columns'), 'name'))->toBe(['comment'])
        ->and($second->json('data.records_read'))->toBe(3);
});

it('goes on from the place in the file where the last run stopped, without reading what came before again', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 3, 'imports.job_seconds' => 0]);
    $rows = ['Great', 'one', 'Great', 'two', 'Great', 'three', 'Great', 'four'];
    $content = "comment\n".implode("\n", $rows)."\n";
    $id = importFile($this->editor, $this->source, $content);

    ($this->work)(['--once' => true]);

    $import = importOf($this->editor, $id);
    $stopped = strlen("comment\nGreat\none\nGreat\n");

    expect(array_keys(rowsOf($id)))->toBe([2, 3, 4])
        ->and($import->resume_offset)->toBe($stopped)
        ->and($import->resume_line)->toBe(4);

    // What was read already is overwritten with rows that would be bad or different. A run that
    // read the file from its start again would trip over them; one that goes on from its place does not.
    $file = ($this->uploads)()[0];
    $changed = "comment\n".str_repeat('x', strlen("Great\none\nGreat"))."\n".substr($content, $stopped);
    expect(strlen($changed))->toBe(strlen($content));
    Storage::disk('uploads')->put($file, $changed);
    ($this->inWorkspace)(fn () => Import::query()->findOrFail($id)->update([
        'file_hash' => FileFingerprint::of($import->workspace_id, $import->source_id, $import->has_header, Storage::disk('uploads')->path($file)),
    ]));

    ($this->work)();

    // Every line once, and the twins after the stop got the keys that follow the twins before it.
    expect(rowsOf($id))->toBe(array_fill_keys(range(2, 9), ['pending', null]))
        ->and(everywhere('import_rows')->where('import_id', $id)->pluck('dedup_key')->unique()->count())->toBe(8)
        ->and(importOf($this->editor, $id)->status)->toBe(ImportStatus::Parsed);

    // As if each row were stored: the upload was changed above, so its rows are not masked from it.
    ($this->inWorkspace)(fn () => DB::table('comments')->insert(everywhere('import_rows')->where('import_id', $id)->pluck('dedup_key')->map(fn (string $key): array => [
        'workspace_id' => $this->editor->workspace->id, 'source_id' => $this->source->id, 'masked_text' => 'stored', 'dedup_key' => $key,
    ])->all()));
    config(['queue.default' => 'sync']);
    $again = importFile($this->editor, $this->source, $content."\n", name: 'again.csv');

    expect(($this->report)($again)->json('data.rows'))->toBe(['read' => 8, 'new' => 0, 'duplicate' => 8, 'rejected' => 0]);
});

it('takes the total of a list and its page from one statement, so they are of one moment', function () {
    $import = importFile($this->editor, $this->source, "comment\nfine\n\"\"\n\"\"\nfine too\ngood\n");
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (str_contains($query->sql, '"import_rows"')) {
            $statements[] = $query->sql;
        }
    });

    $page = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/rows")->assertOk();

    expect($statements)->toHaveCount(1)
        ->and($page->json('meta.total'))->toBe(2)
        ->and($page->json('data'))->toHaveCount(2);

    // A page past the last row has no row to carry the total; it is counted then, and is still right.
    $statements = [];
    $empty = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/rows?reason=invalid_date")->assertOk();
    expect($empty->json('meta.total'))->toBe(0)->and($empty->json('data'))->toBe([]);
});

it('reads the imports of one source one at a time, so a row is never called a copy of one that is then lost', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 2, 'imports.job_seconds' => 0, 'imports.max_rows' => 3]);

    // A writes its first batch, which holds the shared row, and stops for the time being.
    $a = importFile($this->editor, $this->source, "comment\nShared by both\nonly in A\nmore of A\nand more\n");
    ($this->work)(['--once' => true]);

    expect(rowsOf($a))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(importOf($this->editor, $a)->status)->toBe(ImportStatus::Running);

    // B holds the same row. Its job comes up while A is still being read: B waits, and reads nothing.
    $b = importFile($this->editor, $this->source, "comment\nShared by both\n", name: 'b.csv');
    $jobs = DB::table('jobs')->orderBy('id')->pluck('id')->all();
    DB::table('jobs')->where('id', $jobs[0])->update(['available_at' => now()->addHour()->getTimestamp()]);
    ($this->work)(['--once' => true]);

    expect(rowsOf($b))->toBe([])
        ->and(importOf($this->editor, $b)->status)->toBe(ImportStatus::Queued);

    // A goes on and fails: it has more rows than a file may have.
    DB::table('jobs')->update(['available_at' => now()->subMinute()->getTimestamp()]);
    ($this->work)();

    // B was read after A ended, and its row is new: no copy of it is left anywhere else.
    expect(importOf($this->editor, $a)->status)->toBe(ImportStatus::Failed)
        ->and(($this->report)($a)->json('data.failure'))->toBe('too_many_rows')
        ->and(rowsOf($b))->toBe([2 => ['pending', null]])
        ->and(importOf($this->editor, $b)->status)->toBe(ImportStatus::Parsed)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('fails an import that was never started, or that stopped moving, after the configured hours, and deletes its upload', function (string $state) {
    Bus::fake([ImportFileJob::class]);
    $id = $state === 'uploaded'
        ? upload($this->editor, $this->source, "comment\nfine\n")->json('data.id')
        : importFile($this->editor, $this->source, "comment\nfine\n");

    if ($state === 'running') {
        ($this->inWorkspace)(fn () => Import::query()->findOrFail($id)->update(['status' => ImportStatus::Running]));
    }

    $this->travel(23)->hours();
    Artisan::call('imports:clean-uploads');
    expect(($this->uploads)())->toHaveCount(1)->and(importOf($this->editor, $id)->status->value)->toBe($state);

    $this->travel(1)->hours();
    Artisan::call('imports:clean-uploads');

    $import = importOf($this->editor, $id);

    expect(($this->uploads)())->toBe([])
        ->and($import->status)->toBe(ImportStatus::Failed)
        ->and($import->report)->toBe(['reason' => $state === 'uploaded' ? 'not_started' : 'stalled'])
        ->and($import->stored_name)->toBeNull();
})->with(['uploaded', 'queued', 'running']);

it('removes the temporary upload files a dead PHP process left after an hour, and nothing else there', function () {
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'incoming-'.bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    config(['imports.incoming_dir' => $folder]);
    $file = fn (string $name, int $age): string => tap($folder.DIRECTORY_SEPARATOR.$name, function (string $path) use ($age): void {
        file_put_contents($path, A_COMMENT);
        touch($path, now()->getTimestamp() - $age);
    });

    try {
        $orphan = $file('phpAb12Cd', 2 * 3600);
        $inProgress = $file('phpEf34Gh', 60);
        $notPhps = $file('keep.txt', 2 * 3600);

        expect(Artisan::call('imports:clean-uploads'))->toBe(0)
            ->and(Artisan::output())->toContain('uploads deleted: 1')
            ->and(file_exists($orphan))->toBeFalse()
            ->and(file_exists($inProgress))->toBeTrue()
            ->and(file_exists($notPhps))->toBeTrue();
    } finally {
        array_map('unlink', glob($folder.DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($folder);
    }
});

it('sweeps no temporary folder when none is set, or when it is missing', function (string $folder) {
    config(['imports.incoming_dir' => $folder]);

    expect(Artisan::call('imports:clean-uploads'))->toBe(0)
        ->and(Artisan::output())->toContain('uploads deleted: 0');
})->with(['', '/nonexistent/incoming']);

it('keeps the upload of a parsed import while its rows wait for masking, and fails it once nothing has moved for the hours', function () {
    $id = importFile($this->editor, $this->source, "comment\nfine\n");

    $this->travel(config('imports.failed_upload_hours') - 1)->hours();
    Artisan::call('imports:clean-uploads');

    expect(($this->uploads)())->toHaveCount(1)
        ->and(importOf($this->editor, $id)->status)->toBe(ImportStatus::Parsed);

    $this->travel(2)->hours();
    Artisan::call('imports:clean-uploads');

    expect(($this->uploads)())->toBe([])
        ->and(importOf($this->editor, $id)->status)->toBe(ImportStatus::Failed)
        ->and(importOf($this->editor, $id)->report)->toBe(['reason' => 'stalled']);
});

it('deletes the upload of a failed import within 24 hours of the failure, with the schedule as it runs', function (int $minutePastTheHour) {
    $this->travelTo(now()->startOfDay()->addHours(10)->addMinutes($minutePastTheHour));
    $failedAt = now()->toImmutable();
    importFile($this->editor, $this->source, "comment\n\"\"\n");

    expect(($this->uploads)())->toHaveCount(1);

    // The schedule is asked, minute by minute, whether the clean-up is due, as `schedule:run` asks it.
    Artisan::call('schedule:list');
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'imports:clean-uploads'));
    expect($event)->not->toBeNull();
    $deletedAfter = null;
    $sweeps = 0;

    for ($minute = 1; $minute <= 25 * 60 && $deletedAfter === null; $minute++) {
        $this->travelTo($failedAt->addMinutes($minute));

        if ($event->isDue(app())) {
            $sweeps++;
            app(UploadCleanup::class)->sweep();

            if (($this->uploads)() === []) {
                $deletedAfter = $minute;
            }
        }
    }

    // Never later than a day, and not hours early either.
    expect($deletedAfter)->not->toBeNull()
        ->and($deletedAfter)->toBeLessThanOrEqual(24 * 60)
        ->and($deletedAfter)->toBeGreaterThan(23 * 60)
        ->and($sweeps)->toBeGreaterThan(24);
})->with([1, 0, 9, 30, 59]);

it('checks the size of an upload again when the private file is opened', function () {
    Bus::fake([ImportFileJob::class]);
    $id = importFile($this->editor, $this->source, "comment\n".str_repeat("a row of text\n", 200));

    // The limit is lower now than the file is long: as if the file had grown on the disk.
    config(['imports.max_file_bytes' => 1024]);
    ($this->inWorkspace)(fn () => app(ImportProcessor::class)->run($id, microtime(true) + 60));

    expect(($this->report)($id)->json('data.failure'))->toBe('upload_missing')
        ->and(everywhere('import_rows')->count())->toBe(0);
});

it('sets the ceilings of PHP just above the largest file the application takes', function () {
    $ini = parse_ini_file(base_path('docker/php.ini'));
    $megabytes = fn (string $value): int => (int) rtrim($value, 'M') * 1024 * 1024;
    $limit = (int) (require base_path('config/imports.php'))['max_file_bytes'];

    expect($megabytes($ini['upload_max_filesize']))->toBeGreaterThanOrEqual($limit)->toBeLessThanOrEqual($limit + 2 * 1024 * 1024)
        ->and($megabytes($ini['post_max_size']))->toBeGreaterThan($megabytes($ini['upload_max_filesize']))->toBeLessThanOrEqual($limit + 3 * 1024 * 1024);
});
