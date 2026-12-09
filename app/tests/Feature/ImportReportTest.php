<?php

use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Enums\RowStatus;
use App\Imports\ImportFile;
use App\Imports\ImportLifecycle;
use App\Imports\UploadCleanup;
use App\Imports\UploadUnavailable;
use App\Models\ImportRow;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * What comes after the job: the report with its bad rows, the audit entries, the one place the
 * masking stage reads a row from, and the clean-up of uploads.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";
    $this->inWorkspace = fn (Closure $work): mixed => app(WorkspaceContext::class)->run($this->editor->workspace->id, $work);
    $this->uploads = fn (): array => Storage::disk('uploads')->allFiles();
});

it('reports an import with its status and counts, and its bad rows as line and reason code', function () {
    $viewer = actor(Role::Viewer, $this->editor->workspace);
    $content = "comment,stars\nfine,4\n,5\nfine too,many\nfine as well,3\n";
    $import = importFile($this->editor, $this->source, $content, ['text' => 'comment', 'rating' => 'stars']);

    $report = call($viewer->token, 'GET', "{$this->base}/imports/{$import}")->assertOk();

    expect(array_keys($report->json('data')))->toBe(['id', 'source_id', 'format', 'size_bytes', 'has_header', 'status', 'failure', 'held', 'rows', 'created_at', 'finished_at'])
        ->and($report->json('data.format'))->toBe('csv')
        ->and($report->json('data.size_bytes'))->toBe(strlen($content))
        ->and($report->json('data.created_at'))->not->toBeNull()
        ->and($report->json('data.status'))->toBe('parsed')
        ->and($report->json('data.failure'))->toBeNull()
        ->and($report->json('data.rows'))->toBe(['read' => 4, 'new' => 2, 'duplicate' => 0, 'rejected' => 2]);

    call($viewer->token, 'GET', "{$this->base}/imports/{$import}/rows")->assertOk()->assertExactJson([
        'data' => [
            ['line' => 3, 'status' => 'quarantined', 'reason' => 'missing_text', 'skipped' => false],
            ['line' => 4, 'status' => 'quarantined', 'reason' => 'invalid_rating', 'skipped' => false],
        ],
        'meta' => ['total' => 2, 'per_page' => 50, 'next_cursor' => null],
    ]);

    call($viewer->token, 'GET', "{$this->base}/sources/{$this->source->id}/imports")->assertOk()->assertJsonPath('data.0.id', $import)->assertJsonCount(1, 'data');
});

it('takes the count of bad rows and their list from one filter, page after page', function (?string $reason) {
    config(['lists.default_page_size' => 4, 'imports.failure_share' => 0.9]);
    $rows = [];

    foreach (range(1, 23) as $n) {
        $rows[] = match ($n % 4) {
            0 => 'fine,3',
            1 => ',3',
            2 => 'fine,many',
            default => 'fine',
        };
    }

    $import = importFile($this->editor, $this->source, "comment,stars\n".implode("\n", $rows)."\n", ['text' => 'comment', 'rating' => 'stars']);
    $query = $reason === null ? [] : ['reason' => $reason];
    $listed = [];
    $totals = [];
    $cursor = null;

    do {
        $page = $this->withToken($this->editor->token)->getJson("/{$this->base}/imports/{$import}/rows?".http_build_query($query + array_filter(['cursor' => $cursor])))->assertOk();
        array_push($listed, ...$page->json('data'));
        $totals[] = $page->json('meta.total');
        $cursor = $page->json('meta.next_cursor');

        expect(count($page->json('data')))->toBeLessThanOrEqual(4);
    } while ($cursor !== null);

    // Worked out from the rows written above, not from the report.
    $expected = collect($rows)->map(fn (string $row, int $index): array => ['line' => $index + 2, 'reason' => match (true) {
        $row === ',3' => 'missing_text',
        $row === 'fine,many' => 'invalid_rating',
        $row === 'fine' => 'malformed_row',
        default => null,
    }])->filter(fn (array $row): bool => $row['reason'] !== null && ($reason === null || $row['reason'] === $reason))->values();

    expect(array_unique($totals))->toBe([$expected->count()])
        ->and(count($listed))->toBe($expected->count())
        ->and(array_map(fn (array $row): array => ['line' => $row['line'], 'reason' => $row['reason']], $listed))->toBe($expected->all());

    // The count on the report is the same number when nothing narrows the list.
    if ($reason === null) {
        expect(call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->json('data.rows.rejected'))->toBe($expected->count());
    }
})->with([null, 'missing_text', 'invalid_rating', 'malformed_row', 'invalid_date']);

it('lists the rows behind each count of the report, and as many as the count says', function () {
    config(['lists.default_page_size' => 3]);
    $first = importFile($this->editor, $this->source, "ticket,comment\nT-1,one\nT-2,two\nT-3,three\n", ['text' => 'comment', 'external_id' => 'ticket']);
    // Stored, so the second file's T-1 and T-2 are seen before.
    stubBridge();
    maskImport($this->editor->workspace->id, $first);
    $import = importFile($this->editor, $this->source, "ticket,comment\nT-1,one\nT-2,two\nT-4,\nT-5,five\nT-6,six\nT-7,seven\nT-8,eight\n", ['text' => 'comment', 'external_id' => 'ticket'], 'second.csv');
    $counts = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertOk()->json('data.rows');

    expect($counts)->toBe(['read' => 7, 'new' => 4, 'duplicate' => 2, 'rejected' => 1]);

    foreach ($counts as $show => $count) {
        $lines = [];
        $cursor = null;

        do {
            $page = $this->withToken($this->editor->token)->getJson("/{$this->base}/imports/{$import}/rows?".http_build_query(array_filter(['show' => $show, 'cursor' => $cursor])))->assertOk();
            $lines = [...$lines, ...array_column($page->json('data'), 'line')];
            $cursor = $page->json('meta.next_cursor');

            expect($page->json('meta.total'))->toBe($count, "the total of {$show}");
        } while ($cursor !== null);

        expect(count($lines))->toBe($count, "the list of {$show}")
            ->and(array_unique($lines))->toHaveCount($count);
    }

    $this->withToken($this->editor->token)->getJson("/{$this->base}/imports/{$import}/rows?show=everything")->assertUnprocessable();
    expect($first)->toBeInt();
});

it('refuses a filter that is not a reason code', function () {
    $import = importFile($this->editor, $this->source, "comment\nfine\n");

    $this->withToken($this->editor->token)->getJson("/{$this->base}/imports/{$import}/rows?reason=".urlencode("x' or 1=1"))->assertUnprocessable();
});

it('writes an audit entry for each step of an import, as ids and action codes', function () {
    $good = importFile($this->editor, $this->source, "comment\nfine\n", name: 'Ada Lovelace complaints.csv');
    $bad = importFile($this->editor, $this->source, "comment\n\"\"\n", name: 'bad.csv');

    $entries = everywhere('audit_log')->orderBy('id')->get()->map(fn (object $row): array => [$row->action, $row->subject_type, $row->subject_id, $row->user_id])->all();

    expect($entries)->toBe([
        ['import.created', 'import', $good, $this->editor->user->id],
        ['import.started', 'import', $good, $this->editor->user->id],
        // The job has no person.
        ['import.parsed', 'import', $good, null],
        ['import.created', 'import', $bad, $this->editor->user->id],
        ['import.started', 'import', $bad, $this->editor->user->id],
        ['import.failed', 'import', $bad, null],
    ])
        ->and(json_encode(everywhere('audit_log')->get()))->not->toContain('Lovelace', 'complaints', 'csv');
});

it('gives the masking stage the mapped fields of a row by line number, from the upload, after checking its hash', function () {
    $content = "ticket,comment,email,when,stars,product\n"
        ."T-1,\"Late, twice\",ada@example.test,2026-03-01,4,Parcel\n"
        ."T-2,,grace@example.test,2026-03-02,5,Parcel\n"
        ."T-3,\"Two lines\nin one cell\",alan@example.test,2026-03-03,2,Letter\n"
        ."T-4,=SUM(A1:A9),edsger@example.test,2026-03-04,1,Letter\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'date' => 'when', 'rating' => 'stars', 'labels' => ['product']];
    $id = importFile($this->editor, $this->source, $content, $mapping);
    $import = importOf($this->editor, $id);
    $file = app(ImportFile::class);

    $rows = $file->rows($import, [2, 3, 4, 6, 99]);

    // Line 3 is a bad row and line 99 is not in the file; line 4 is the record that starts there.
    expect(array_keys($rows))->toBe([2, 4, 6])
        ->and(array_diff_key(get_object_vars($rows[2]), ['next' => true]))->toBe([
            'line' => 2, 'problem' => null, 'text' => 'Late, twice', 'externalId' => 'T-1', 'date' => '2026-03-01T00:00:00Z',
            'rating' => 4, 'language' => null, 'labels' => ['product' => 'Parcel'],
        ])
        ->and($rows[4]->text)->toBe("Two lines\nin one cell")
        // A cell that looks like a formula is text like any other.
        ->and($rows[6]->text)->toBe('=SUM(A1:A9)')
        ->and($file->rows($import, [6])[6]->externalId)->toBe('T-4');

    // The email column was never mapped, so no row carries it.
    expect(serialize(array_map(get_object_vars(...), $rows)))->not->toContain('example.test');

    // A file that is no longer the one that was uploaded is not read at all.
    Storage::disk('uploads')->put(($this->uploads)()[0], str_replace('Late', 'Soon', $content));
    expect(fn () => $file->rows($import, [2]))->toThrow(UploadUnavailable::class, 'upload_missing');

    Storage::disk('uploads')->delete(($this->uploads)()[0]);
    expect(fn () => $file->rows($import, [2]))->toThrow(UploadUnavailable::class, 'upload_missing');
});

it('keeps the upload while rows wait for masking, and deletes it once none is pending', function () {
    $id = importFile($this->editor, $this->source, "comment\nfine\nalso fine\n");
    $cleanup = app(ImportLifecycle::class);
    $mask = fn (int $line) => ($this->inWorkspace)(fn () => ImportRow::query()->where('import_id', $id)->where('line_number', $line)->update(['status' => RowStatus::Stored]));

    expect(($this->uploads)())->toHaveCount(1)
        ->and(($this->inWorkspace)(fn () => $cleanup->finishWhenMasked($id)))->toBeFalse();

    // The clean-up leaves an unfinished import alone within its hours, however often it runs.
    $this->travel(config('imports.failed_upload_hours') - 1)->hours();
    Artisan::call('imports:clean-uploads');
    expect(Artisan::call('imports:clean-uploads'))->toBe(0)
        ->and(($this->uploads)())->toHaveCount(1);

    $mask(2);
    expect(($this->inWorkspace)(fn () => $cleanup->finishWhenMasked($id)))->toBeFalse()
        ->and(($this->uploads)())->toHaveCount(1);

    $mask(3);
    expect(($this->inWorkspace)(fn () => $cleanup->finishWhenMasked($id)))->toBeTrue()
        ->and(($this->uploads)())->toBe([])
        ->and(importOf($this->editor, $id)->status)->toBe(ImportStatus::Finished)
        ->and(importOf($this->editor, $id)->stored_name)->toBeNull()
        ->and(importOf($this->editor, $id)->finished_at)->not->toBeNull()
        ->and(everywhere('audit_log')->where('action', 'import.finished')->where('subject_id', $id)->count())->toBe(1);
});

it('lets the scheduled clean-up finish an import whose rows were all masked', function () {
    $id = importFile($this->editor, $this->source, "comment\nfine\n");
    ($this->inWorkspace)(fn () => ImportRow::query()->where('import_id', $id)->update(['status' => RowStatus::Stored]));

    Artisan::call('imports:clean-uploads');

    expect(Artisan::output())->toContain('uploads deleted: 1')
        ->and(($this->uploads)())->toBe([])
        ->and(importOf($this->editor, $id)->status)->toBe(ImportStatus::Finished);
});

it('deletes the upload of a failed import after 24 hours at the latest, and not before', function () {
    $failed = importFile($this->editor, $this->source, "comment\n\"\"\n");

    expect(importOf($this->editor, $failed)->status)->toBe(ImportStatus::Failed)
        ->and(($this->uploads)())->toHaveCount(1);

    $this->travel(23)->hours();
    // Another workspace, with an import parsed since, whose rows wait for masking: the command walks them all.
    $other = actor(Role::Editor);
    $waiting = importFile($other, sourceIn($other->workspace), "comment\nfine\n");
    Artisan::call('imports:clean-uploads');
    expect(($this->uploads)())->toHaveCount(2);

    $this->travel(61)->minutes();
    Artisan::call('imports:clean-uploads');

    expect(($this->uploads)())->toHaveCount(1)
        ->and(importOf($this->editor, $failed)->stored_name)->toBeNull()
        ->and(importOf($this->editor, $failed)->status)->toBe(ImportStatus::Failed)
        ->and(importOf($other, $waiting)->stored_name)->not->toBeNull()
        // The rows of the failed import stay: its report still lists them.
        ->and(rowsOf($failed))->toBe([2 => ['quarantined', 'missing_text']]);

    // The preview of an import whose upload is gone says so, and reads nothing.
    call($this->editor->token, 'GET', "{$this->base}/imports/{$failed}/preview")->assertStatus(409);
});

it('deletes an upload that was never started after a day, and a file on the disk that no import names', function () {
    $never = upload($this->editor, $this->source, "comment\nfine\n")->json('data.id');
    $orphan = "{$this->editor->workspace->id}/".str_repeat('ab', 20);
    Storage::disk('uploads')->put($orphan, "comment\nleft behind\n");
    // Not the name of an upload: never touched.
    Storage::disk('uploads')->put('notes/readme', 'kept');

    Artisan::call('imports:clean-uploads');
    expect(($this->uploads)())->toHaveCount(3);

    // The file's own age decides for an orphan; the clock of the test does not move the disk's.
    touch(Storage::disk('uploads')->path($orphan), time() - 7200);
    $this->travel(25)->hours();
    Artisan::call('imports:clean-uploads');

    $import = importOf($this->editor, $never);

    expect(($this->uploads)())->toBe(['notes/readme'])
        ->and($import->status)->toBe(ImportStatus::Failed)
        ->and($import->report)->toBe(['reason' => 'not_started'])
        ->and($import->stored_name)->toBeNull();

    call($this->editor->token, 'POST', "{$this->base}/imports/{$never}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(409);
});

it('runs the clean-up on the schedule, at the interval the sweep allows for', function () {
    Artisan::call('schedule:list');

    expect(Artisan::output())->toMatch('/\*\/'.UploadCleanup::SWEEP_MINUTES.' \* \* \* \*\s+php artisan imports:clean-uploads/');
});
