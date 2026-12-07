<?php

use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Imports\ImportProcessor;
use App\Imports\Uploads;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Things that happen one after another around an upload: the same file sent again with another
 * word about its first row, the imports of a source taking their turn, the sweep meeting files
 * that are gone or imports that wait, and what a file must look like to be read at all.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";
    $this->report = fn (int $import) => call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();
    $this->work = fn (array $options = []): int => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0] + $options);
    $this->uploads = fn (): array => Storage::disk('uploads')->allFiles();
    $this->status = fn (int $import): string => importOf($this->editor, $import)->status->value;
});

it('does not answer an upload with an earlier one that was made with the other word about its first row', function () {
    $content = "My parcel never arrived\nStill waiting\n";
    $preview = fn (int $import) => call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertOk();

    // Left as it is, the first row is taken for column names: short enough to be one.
    $first = upload($this->editor, $this->source, $content)->assertCreated()->json('data.id');
    expect(array_column($preview($first)->json('data.columns'), 'name'))->toBe(['My parcel never arrived']);

    // The same bytes again, now said to hold no column names: a new import, and the first one is gone with its file.
    $again = upload($this->editor, $this->source, $content, hasHeader: false)->assertCreated()->assertJsonPath('data.has_header', false);
    $second = $again->json('data.id');

    expect($second)->not->toBe($first)
        ->and(everywhere('imports')->pluck('id')->all())->toBe([$second])
        ->and(($this->uploads)())->toHaveCount(1)
        ->and(array_column($preview($second)->json('data.columns'), 'name'))->toBe(['column_1'])
        ->and($again->getContent().$preview($second)->getContent())->not->toContain('parcel')
        ->and(json_encode([everywhere('imports')->get(), everywhere('sources')->get()]))->not->toContain('parcel');
    call($this->editor->token, 'GET', "{$this->base}/imports/{$first}")->assertNotFound();
    call($this->editor->token, 'GET', "{$this->base}/imports/{$first}/preview")->assertNotFound();

    // The same choice again is the same import.
    upload($this->editor, $this->source, $content, hasHeader: false)->assertOk()->assertJsonPath('data.id', $second);

    // Once it is started it is no longer replaced: the other choice is an import beside it.
    call($this->editor->token, 'POST', "{$this->base}/imports/{$second}/start", ['column_mapping' => ['text' => 'column_1']])->assertStatus(202);
    $third = upload($this->editor, $this->source, $content, hasHeader: true)->assertCreated()->assertJsonPath('data.has_header', true)->json('data.id');
    upload($this->editor, $this->source, $content, hasHeader: false)->assertOk()->assertJsonPath('data.id', $second);
    upload($this->editor, $this->source, $content)->assertOk()->assertJsonPath('data.id', $third);

    expect(everywhere('imports')->orderBy('id')->pluck('id')->all())->toBe([$second, $third])
        ->and(rowsOf($second))->toBe([1 => ['pending', null], 2 => ['pending', null]])
        // What was replaced is on record as an id and a code.
        ->and(everywhere('audit_log')->where('action', 'import.replaced')->pluck('subject_id')->all())->toBe([$first]);
});

it('knows a JSON file again whatever is said about a first row, which it does not have', function () {
    $first = upload($this->editor, $this->source, '[{"comment": "fine"}]', 'feedback.json', hasHeader: true)->assertCreated()->json('data.id');

    upload($this->editor, $this->source, '[{"comment": "fine"}]', 'feedback.json', hasHeader: false)->assertOk()->assertJsonPath('data.id', $first);
    expect(everywhere('imports')->count())->toBe(1);
});

it('goes on listing the disk when files disappear between the listing and the reading', function () {
    $other = actor(Role::Editor);
    importFile($this->editor, $this->source, "comment\none\n");
    importFile($this->editor, $this->source, "comment\ntwo\n", name: 'b.csv');
    importFile($other, sourceIn($other->workspace), "comment\nthree\n");
    $seen = [];

    foreach (app(Uploads::class)->all() as [$workspace, $name]) {
        $seen[] = "{$workspace}/{$name}";

        // As a worker or a deletion would: the files not yet read are removed while the first is handled.
        foreach (array_diff(($this->uploads)(), $seen) as $file) {
            Storage::disk('uploads')->delete($file);
        }
    }

    expect($seen)->toHaveCount(1);
});

it('lets one upload that cannot be dealt with stop neither the rest nor another workspace', function () {
    $other = actor(Role::Editor);
    $mine = importFile($this->editor, $this->source, "comment\n\"\"\n");
    $second = importFile($this->editor, $this->source, "comment\n\"\"\n\"\"\n", name: 'b.csv');
    $theirs = importFile($other, sourceIn($other->workspace), "comment\n\"\"\n");
    $this->travel(25)->hours();

    // The database fails whenever the first import is released.
    DB::listen(function (QueryExecuted $query) use ($mine): void {
        // The bindings are the new value, the time, then the id of the row.
        if (str_starts_with($query->sql, 'update "imports" set "stored_name"') && ($query->bindings[2] ?? null) === $mine) {
            throw new RuntimeException('the database gave up on this one');
        }
    });

    // The command says that something went wrong, after it has dealt with everything else.
    expect(Artisan::call('imports:clean-uploads'))->toBe(1)
        ->and(Artisan::output())->toContain('uploads deleted: 2')->toContain('could not be dealt with: 1')
        ->and(($this->uploads)())->toHaveCount(1)
        ->and(importOf($this->editor, $mine)->stored_name)->not->toBeNull()
        ->and(importOf($this->editor, $second)->stored_name)->toBeNull()
        ->and(importOf($other, $theirs)->stored_name)->toBeNull();
});

it('reads the imports of a source in the order they were started, whichever job arrives first', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 2, 'imports.job_seconds' => 0]);
    // The newest job on the queue for an import.
    $job = fn (int $import): int => (int) DB::table('jobs')->orderByDesc('id')->get()
        ->first(fn (object $row): bool => unserialize(json_decode($row->payload, true)['data']['command'])->importId === $import)->id;
    // Lets the worker take one job, and only the one named.
    $only = function (int $id): void {
        DB::table('jobs')->update(['available_at' => now()->addHour()->getTimestamp()]);
        DB::table('jobs')->where('id', $id)->update(['available_at' => now()->subMinute()->getTimestamp()]);
        ($this->work)(['--once' => true]);
    };

    // A is being read. B is started and waits; C is started after B.
    $a = importFile($this->editor, $this->source, "comment\na one\na two\na three\n");
    $only($job($a));
    $b = importFile($this->editor, $this->source, "comment\nb one\n", name: 'b.csv');
    $only($job($b));
    $c = importFile($this->editor, $this->source, "comment\nc one\n", name: 'c.csv');
    $jobOfC = $job($c);

    expect([($this->status)($a), ($this->status)($b), ($this->status)($c)])->toBe(['running', 'queued', 'queued']);

    // A ends and queues a job for B, the one that waits longest. C's own job is older than that job and comes up first.
    $only($job($a));
    expect(($this->status)($a))->toBe('parsed');
    $only($jobOfC);

    // C does not go ahead of B.
    expect([($this->status)($b), ($this->status)($c)])->toBe(['queued', 'queued'])
        ->and(rowsOf($c))->toBe([]);

    $only($job($b));
    expect([($this->status)($b), ($this->status)($c)])->toBe(['parsed', 'queued']);

    $only($job($c));
    expect(($this->status)($c))->toBe('parsed')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('does not take waiting for stalling: a queued import behind one that moves keeps its upload', function () {
    config(['queue.default' => 'database', 'imports.batch_rows' => 1, 'imports.job_seconds' => 0]);
    $a = importFile($this->editor, $this->source, "comment\na one\na two\na three\n");
    ($this->work)(['--once' => true]);
    $b = importFile($this->editor, $this->source, "comment\nb one\n", name: 'b.csv');

    // B waits for longer than the hours, while A goes on, a batch at a time.
    $this->travel(25)->hours();
    DB::table('jobs')->orderBy('id')->limit(1)->update(['available_at' => now()->subMinute()->getTimestamp()]);
    ($this->work)(['--once' => true]);
    Artisan::call('imports:clean-uploads');

    expect(importOf($this->editor, $a)->status)->toBe(ImportStatus::Running)
        ->and(importOf($this->editor, $b)->status)->toBe(ImportStatus::Queued)
        ->and(($this->uploads)())->toHaveCount(2);
});

it('deals with a stalled import before the ones that wait for it, and does not expire a waiter it has just woken', function (string $metFirst) {
    config(['queue.default' => 'database', 'imports.batch_rows' => 1, 'imports.job_seconds' => 0]);
    $a = importFile($this->editor, $this->source, "comment\na one\na two\n");
    ($this->work)(['--once' => true]);
    $b = importFile($this->editor, $this->source, "comment\nb one\n", name: 'b.csv');
    // The worker is gone, and its jobs with it.
    DB::table('jobs')->delete();
    $file = fn (int $import): string => "{$this->editor->workspace->id}/".importOf($this->editor, $import)->stored_name;
    $files = ['a' => $file($a), 'b' => $file($b)];

    // More than the hours pass: A stopped moving, and B has waited as long.
    $this->travel(25)->hours();

    // The sweep meets one of the two first; the other is out of its sight for that pass.
    $later = $metFirst === 'a' ? 'b' : 'a';
    Storage::disk('uploads')->move($files[$later], 'aside/file');
    Artisan::call('imports:clean-uploads');
    Storage::disk('uploads')->move('aside/file', $files[$later]);
    Artisan::call('imports:clean-uploads');
    Artisan::call('imports:clean-uploads');

    // A failed and lost its upload. B was woken, with a job, and is not failed for having waited.
    expect(importOf($this->editor, $a)->status)->toBe(ImportStatus::Failed)
        ->and(importOf($this->editor, $a)->report)->toBe(['reason' => 'stalled'])
        ->and(importOf($this->editor, $b)->status)->toBe(ImportStatus::Queued)
        ->and(($this->uploads)())->toBe([$files['b']])
        ->and(DB::table('jobs')->count())->toBe(1);

    // Still no worker, for the hours once more: now B itself has stalled.
    $this->travel(25)->hours();
    Artisan::call('imports:clean-uploads');

    expect(importOf($this->editor, $b)->report)->toBe(['reason' => 'stalled'])
        ->and(($this->uploads)())->toBe([]);
})->with(['a', 'b']);

it('refuses a CSV file whose delimiter cannot be told, with a reason code and without repeating it', function () {
    $response = upload($this->editor, $this->source, "Great, thanks;web\n", hasHeader: false)->assertUnprocessable();

    expect($response->json('reason'))->toBe('delimiter_unclear')
        ->and($response->getContent())->not->toContain('Great', 'thanks')
        ->and(everywhere('imports')->count())->toBe(0);

    // With more rows the file itself says which it is, with column names or without.
    $positional = importFile($this->editor, $this->source, "Great, thanks;web\nSlow delivery;store\nFine;web\n", ['text' => 'column_1'], hasHeader: false);
    $named = importFile($this->editor, $this->source, "comment;channel\nGood, thank you;web\nLate delivery;store\n", ['text' => 'comment'], 'named.csv');

    expect(rowsOf($positional))->toBe([1 => ['pending', null], 2 => ['pending', null], 3 => ['pending', null]])
        ->and(rowsOf($named))->toBe([2 => ['pending', null], 3 => ['pending', null]]);
});

it('refuses a JSON array with a comma missing between two elements, which would lose both', function () {
    $content = '[{"comment":"one"} {"comment":"two"},{"comment":"three"}]';

    upload($this->editor, $this->source, $content, 'feedback.json')->assertUnprocessable()->assertJsonPath('reason', 'invalid_json');

    // Looked at only as far as its first record, the file is taken; the job then finds the fault.
    config(['imports.preview_rows' => 1]);
    $import = importFile($this->editor, $this->source, $content, name: 'feedback.json');

    expect(($this->report)($import)->json('data.status'))->toBe('failed')
        ->and(($this->report)($import)->json('data.failure'))->toBe('invalid_json');
});

it('compares the share of bad rows in whole numbers, so a file exactly at the threshold passes', function (float $share, int $bad, int $of, bool $over) {
    expect(ImportProcessor::overShare($bad, $of, $share))->toBe($over);
})->with([
    [0.29, 29000, 100000, false],
    [0.29, 29001, 100000, true],
    [0.5, 1, 2, false],
    [0.5, 2, 3, true],
    [0.1, 1, 10, false],
    [0.7, 7, 10, false],
    [0.7, 8, 10, true],
    [0.0, 0, 5, false],
    [0.0, 1, 5, true],
    [1.0, 5, 5, false],
]);

it('stops early at a decimal threshold only once the bad rows are past it, not when they are exactly on it', function () {
    config(['imports.batch_rows' => 29, 'imports.failure_share' => 0.29, 'imports.max_rows' => 100]);
    // Twenty-nine bad rows first, then seventy-one good ones: 29 of 100, which is the threshold and not above it.
    $rows = [...array_fill(0, 29, '""'), ...array_map(fn (int $n): string => "good {$n}", range(1, 71))];

    $import = importFile($this->editor, $this->source, "comment\n".implode("\n", $rows)."\n");

    expect(($this->report)($import)->json('data.status'))->toBe('parsed')
        ->and(($this->report)($import)->json('data.rows'))->toBe(['read' => 100, 'new' => 71, 'duplicate' => 0, 'rejected' => 29]);
});
