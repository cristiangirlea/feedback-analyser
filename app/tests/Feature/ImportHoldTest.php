<?php

use App\Enums\Role;
use App\Imports\ImportHold;
use App\Imports\ImportLifecycle;
use App\Imports\ImportNotHeld;
use App\Imports\UploadCleanup;
use App\Jobs\MaskImportJob;
use App\Masking\MaskingLease;
use App\Masking\MaskingProcessor;
use App\Masking\MaskingResume;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * An import that masking holds for a row whose jobs kept ending without an answer, and what a
 * person who may manage sources does about it: skip the row, or resume. Against the stub bridge
 * in this process, as in MaskingTest.
 */

// A skip as the endpoint makes it, after the workspace's row: the first lock of the one lock order.
function holdSkip(int $importId, int $userId): mixed
{
    return DB::transaction(function () use ($importId, $userId): mixed {
        app(WorkspaceLocks::class)->workspace();

        return app(ImportHold::class)->skip($importId, $userId);
    });
}

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    $this->run = fn (int $import): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50));
    $this->uri = fn (int $import, string $action): string => "api/v1/workspaces/{$this->workspace}/imports/{$import}/{$action}";
    $this->audit = fn (): array => everywhere('audit_log')->whereIn('action', ['import.row_skipped', 'import.resumed'])->orderBy('id')->get(['user_id', 'action', 'subject_type', 'subject_id'])->map(fn (object $e): array => (array) $e)->all();

    // Line 2 times out with no retries left, so the first run holds the import before line 3 is tried.
    $this->held = function (array $texts = ['Ada Lovelace poison', 'Ada Lovelace healthy']): int {
        config(['masking.retries' => 0]);
        $this->bridge->script(['timed_out']);
        $import = importFile($this->editor, $this->source, "comment\n".implode("\n", $texts)."\n");
        // The worker let go of the queued run's lock when it took the run that held the import.
        releaseMaskingLock($import);
        expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE);

        return $import;
    };
});

it('shows the hold in the report, by line and reason since when, and nothing of the row', function () {
    $import = ($this->held)();
    $shown = call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/imports/{$import}")->assertOk()->json('data');

    expect($shown['status'])->toBe('parsed')
        ->and($shown['held'])->toBe(['line' => 2, 'reason' => 'mask_timed_out', 'since' => importOf($this->editor, $import)->mask_held_at->toIso8601ZuluString()])
        ->and(json_encode($shown))->not->toContain('Ada', 'poison')
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);
});

it('quarantines the held row when it is skipped, shows it as skipped, logs who did it, and goes on with the next rows', function () {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);

    $answer = call($this->editor->token, 'POST', ($this->uri)($import, 'skip'))->assertOk()->json('data');

    expect($answer['held'])->toBeNull()
        ->and($answer['rows']['rejected'])->toBe(1)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['pending', null]])
        ->and(call($this->editor->token, 'GET', ($this->uri)($import, 'rows'))->assertOk()->json('data'))->toBe([['line' => 2, 'status' => 'quarantined', 'reason' => 'mask_timed_out', 'skipped' => true]])
        ->and(($this->audit)())->toBe([['user_id' => $this->editor->user->id, 'action' => 'import.row_skipped', 'subject_type' => 'import_row', 'subject_id' => everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('id')]]);
    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import && $job->workspaceId === $this->workspace);

    // The run the skip queued masks line 3, and ends the import.
    releaseMaskingLock($import);
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('ends the hold on resume, starts the held row again with a fresh count of retries, and logs who did it', function () {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);

    $answer = call($this->editor->token, 'POST', ($this->uri)($import, 'resume'))->assertOk()->json('data');
    $row = everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->first(['status', 'mask_faults', 'mask_retry_from']);

    expect($answer['held'])->toBeNull()
        ->and((array) $row)->toBe(['status' => 'pending', 'mask_faults' => 1, 'mask_retry_from' => 1])
        ->and(($this->audit)())->toBe([['user_id' => $this->editor->user->id, 'action' => 'import.resumed', 'subject_type' => 'import', 'subject_id' => $import]]);
    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import);

    // The bridge masks it now.
    releaseMaskingLock($import);
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished');
});

it('refuses a skip or a resume with a 409 and a code when the import is not held, so a second call changes nothing', function (string $action) {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);

    call($this->editor->token, 'POST', ($this->uri)($import, $action))->assertOk();
    $rows = rowsOf($import);
    $audit = ($this->audit)();

    foreach (['skip', 'resume'] as $again) {
        call($this->editor->token, 'POST', ($this->uri)($import, $again))->assertStatus(409)->assertJsonPath('reason', ImportNotHeld::CODE);
    }

    expect(rowsOf($import))->toBe($rows)
        ->and(($this->audit)())->toBe($audit);
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
})->with(['skip', 'resume']);

it('refuses a skip or a resume of an import that was never held, or that has ended', function (string $action) {
    Bus::fake([MaskImportJob::class]);
    $uploaded = upload($this->editor, $this->source, "comment\none\n")->assertCreated()->json('data.id');
    $import = ($this->held)();
    call($this->editor->token, 'POST', ($this->uri)($import, 'skip'))->assertOk();
    releaseMaskingLock($import);
    ($this->run)($import);

    expect(importOf($this->editor, $import)->status->value)->toBe('finished');

    foreach ([$uploaded, $import] as $id) {
        call($this->editor->token, 'POST', ($this->uri)($id, $action))->assertStatus(409)->assertJsonPath('reason', ImportNotHeld::CODE);
    }
})->with(['skip', 'resume']);

it('lets only a member who may manage sources in the import\'s own workspace skip or resume', function (string $action) {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    $viewer = actor(Role::Viewer, $this->editor->workspace);
    $elsewhere = actor(Role::Owner);
    $before = everywhere('imports')->where('id', $import)->first(['mask_held_line', 'mask_held_reason', 'mask_held_at']);

    // A viewer of the workspace is refused; an owner of another workspace is told it does not exist, with its own workspace or this one in the address.
    call($viewer->token, 'POST', ($this->uri)($import, $action))->assertForbidden();
    call($elsewhere->token, 'POST', "api/v1/workspaces/{$elsewhere->workspace->id}/imports/{$import}/{$action}")->assertNotFound();
    call($elsewhere->token, 'POST', ($this->uri)($import, $action))->assertNotFound();

    expect(everywhere('imports')->where('id', $import)->first(['mask_held_line', 'mask_held_reason', 'mask_held_at']))->toEqual($before)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(($this->audit)())->toBe([]);
    Bus::assertNotDispatched(MaskImportJob::class);

    // An owner of the workspace may.
    call(actor(Role::Owner, $this->editor->workspace)->token, 'POST', ($this->uri)($import, $action))->assertOk();
})->with(['skip', 'resume']);

it('lets the lease and the import\'s lock decide when a skip races a run for the held row, so no row is both stored and quarantined', function () {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    call($this->editor->token, 'POST', ($this->uri)($import, 'resume'))->assertOk();
    releaseMaskingLock($import);
    $refused = null;
    $taken = null;

    // Run A sends line 3 first; while the bridge has its job, A's lease runs out and run B takes
    // the import: B is given line 3's job by its key, then line 2 times out for B, which holds the
    // import, and a person skips line 2.
    $this->bridge->script(['ok', 'ok', 'timed_out']);
    $this->transport->afterFirstSubmission(function () use ($import, &$taken): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
        $taken = ($this->run)($import);
        app(WorkspaceContext::class)->run($this->workspace, fn () => holdSkip($import, $this->editor->user->id));
    });

    // A's answer for line 3 comes back, but A no longer holds the lease: B stored it, once.
    expect(($this->run)($import))->toBe([MaskingProcessor::DONE, 0])
        ->and($taken)->toBe([MaskingProcessor::DONE, 0])
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_skipped')->all())->toBe([true, false])
        ->and(everywhere('comments')->count())->toBe(1);

    // The other order: a resumed run has the held row with the bridge when a skip comes; nothing holds the import then, so the skip is refused and the run stores the row.
    $second = ($this->held)(['Grace Hopper poison']);
    call($this->editor->token, 'POST', ($this->uri)($second, 'resume'))->assertOk();
    releaseMaskingLock($second);
    $this->bridge->script(['ok']);
    $this->transport->afterFirstSubmission(function () use ($second, &$refused): void {
        try {
            app(WorkspaceContext::class)->run($this->workspace, fn () => holdSkip($second, $this->editor->user->id));
        } catch (ImportNotHeld $e) {
            $refused = $e;
        }
    });

    expect(($this->run)($second)[0])->toBe(MaskingProcessor::DONE)
        ->and($refused)->toBeInstanceOf(ImportNotHeld::class)
        ->and(rowsOf($second))->toBe([2 => ['stored', null]])
        ->and(everywhere('import_rows')->where('import_id', $second)->value('mask_skipped'))->toBeFalse();
});

it('fails a hold nobody acted on once the hours an upload is kept after a failure are over, names the held row, and deletes the upload at once', function (string $by) {
    $import = ($this->held)();
    $began = importOf($this->editor, $import)->mask_held_at;
    $end = function () use ($by, $import): void {
        if ($by === 'the clean-up') {
            app(UploadCleanup::class)->sweep();

            return;
        }

        Bus::fake([MaskImportJob::class]);
        $queued = app(MaskingResume::class)->resume();

        if ($queued > 0) {
            releaseMaskingLock($import);
            ($this->run)($import);
        }
    };

    // Just before: still held, though the stall rule would long have failed an import that had not moved for this long.
    $this->travelTo($began->copy()->addHours(config('imports.failed_upload_hours'))->subSecond());
    $end();
    ($this->run)($import);

    expect(importOf($this->editor, $import)->status->value)->toBe('parsed')
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and($this->bridge->submissions())->toBe(1);

    // Just after: failed with its own code, the upload gone, the held row named by line and reason.
    $this->travelTo($began->copy()->addHours(config('imports.failed_upload_hours'))->addSecond());
    $end();
    $shown = call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/imports/{$import}")->assertOk()->json('data');

    expect($shown['status'])->toBe('failed')
        ->and($shown['failure'])->toBe(ImportLifecycle::HELD_UNRESOLVED)
        ->and(importOf($this->editor, $import)->report)->toEqual(['reason' => ImportLifecycle::HELD_UNRESOLVED, 'held' => ['line' => 2, 'reason' => 'mask_timed_out']])
        ->and([$shown['held']['line'], $shown['held']['reason']])->toBe([2, 'mask_timed_out'])
        ->and(importOf($this->editor, $import)->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);

    // Too late for a person now.
    call($this->editor->token, 'POST', ($this->uri)($import, 'skip'))->assertStatus(409);
})->with(['the clean-up', 'the scheduled resume']);
