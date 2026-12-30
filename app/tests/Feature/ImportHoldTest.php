<?php

use App\Enums\Role;
use App\Imports\HoldChanged;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * An import that masking holds for a row whose jobs kept ending without an answer, and what a
 * person who may manage sources does about it: skip the row, or resume. Against the stub bridge
 * in this process, as in MaskingTest.
 */

// An id of no hold, for a call that must be refused before any hold is compared.
const NO_SUCH_HOLD = '00000000-0000-4000-8000-000000000000';

// A skip as the endpoint makes it, after the workspace's row: the first lock of the one lock order.
function holdSkip(int $importId, string $holdId, int $userId): mixed
{
    return DB::transaction(function () use ($importId, $holdId, $userId): mixed {
        app(WorkspaceLocks::class)->workspace();

        return app(ImportHold::class)->skip($importId, $holdId, $userId);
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
    $this->hold = fn (int $import): array => (array) everywhere('imports')->where('id', $import)->first(['mask_hold_id', 'mask_held_line', 'mask_held_reason', 'mask_held_at']);

    // Line 2 times out with no retries left, so the first run holds the import before line 3 is tried.
    $this->held = function (array $texts = ['Ada Lovelace poison', 'Ada Lovelace healthy'], string $header = 'comment', array $mapping = ['text' => 'comment']): int {
        // One text to a job: each row here has one, so the script's first step is line 2's job alone.
        config(['masking.retries' => 0, 'masking.texts_per_job' => 1]);
        $this->bridge->script(['timed_out']);
        $import = importFile($this->editor, $this->source, "{$header}\n".implode("\n", $texts)."\n", $mapping);
        // The worker let go of the queued run's lock when it took the run that held the import.
        releaseMaskingLock($import);
        expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE);

        return $import;
    };
});

it('shows the hold in the report, by its id, line and reason, since when and until when, and nothing of the row', function () {
    $import = ($this->held)();
    $shown = call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/imports/{$import}")->assertOk()->json('data');
    $since = importOf($this->editor, $import)->mask_held_at;

    expect($shown['status'])->toBe('parsed')
        ->and($shown['held'])->toBe([
            'id' => importOf($this->editor, $import)->mask_hold_id,
            'line' => 2,
            'reason' => 'mask_timed_out',
            'since' => $since->toIso8601ZuluString(),
            'until' => $since->copy()->addHours(config('imports.failed_upload_hours'))->toIso8601ZuluString(),
        ])
        ->and($shown['held']['id'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and(json_encode($shown))->not->toContain('Ada', 'poison')
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);
});

it('gives the deadline of the hours set for an upload kept after a failure, in the hold and in the failure', function () {
    config(['imports.failed_upload_hours' => 2]);
    $import = ($this->held)();
    $since = importOf($this->editor, $import)->mask_held_at;
    $until = $since->copy()->addHours(2)->toIso8601ZuluString();

    expect(call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/imports/{$import}")->json('data.held.until'))->toBe($until);

    $this->travelTo($since->copy()->addHours(2)->addSecond());
    app(UploadCleanup::class)->sweep();
    $shown = call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/imports/{$import}")->assertOk()->json('data');

    expect($shown['failure'])->toBe(ImportLifecycle::HELD_UNRESOLVED)
        ->and($shown['held'])->toBe(['id' => null, 'line' => 2, 'reason' => 'mask_timed_out', 'since' => null, 'until' => $until]);
});

it('gives every hold an id of its own, also a second hold of the same row', function () {
    $import = ($this->held)(['Ada Lovelace poison']);
    $first = importOf($this->editor, $import)->mask_hold_id;
    Bus::fake([MaskImportJob::class]);

    call($this->editor->token, 'POST', ($this->uri)($import, 'resume'), ['hold' => $first])->assertOk();
    expect(importOf($this->editor, $import)->mask_hold_id)->toBeNull();

    $this->bridge->script(['timed_out']);
    releaseMaskingLock($import);
    ($this->run)($import);

    expect(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and(importOf($this->editor, $import)->mask_hold_id)->not->toBeNull()->not->toBe($first);
});

it('quarantines the held row when it is skipped, shows it as skipped, logs who did it, and goes on with the next rows', function () {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);

    $answer = call($this->editor->token, 'POST', ($this->uri)($import, 'skip'), holdOf($import))->assertOk()->json('data');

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

    $answer = call($this->editor->token, 'POST', ($this->uri)($import, 'resume'), holdOf($import))->assertOk()->json('data');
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
    $hold = holdOf($import);

    call($this->editor->token, 'POST', ($this->uri)($import, $action), $hold)->assertOk();
    $rows = rowsOf($import);
    $audit = ($this->audit)();

    foreach (['skip', 'resume'] as $again) {
        call($this->editor->token, 'POST', ($this->uri)($import, $again), $hold)->assertStatus(409)->assertJsonPath('reason', ImportNotHeld::CODE);
    }

    expect(rowsOf($import))->toBe($rows)
        ->and(($this->audit)())->toBe($audit);
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
})->with(['skip', 'resume']);

it('refuses a skip or a resume of an import that was never held, or that has ended', function (string $action) {
    Bus::fake([MaskImportJob::class]);
    $uploaded = upload($this->editor, $this->source, "comment\none\n")->assertCreated()->json('data.id');
    $import = ($this->held)();
    call($this->editor->token, 'POST', ($this->uri)($import, 'skip'), holdOf($import))->assertOk();
    releaseMaskingLock($import);
    ($this->run)($import);

    expect(importOf($this->editor, $import)->status->value)->toBe('finished');

    foreach ([$uploaded, $import] as $id) {
        call($this->editor->token, 'POST', ($this->uri)($id, $action), ['hold' => NO_SUCH_HOLD])->assertStatus(409)->assertJsonPath('reason', ImportNotHeld::CODE);
    }
})->with(['skip', 'resume']);

it('refuses a skip or a resume that names no hold, or not as an id', function (string $action, array $body) {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    $before = ($this->hold)($import);

    call($this->editor->token, 'POST', ($this->uri)($import, $action), $body)->assertStatus(422)->assertJsonValidationErrors('hold');

    expect(($this->hold)($import))->toEqual($before)
        ->and(($this->audit)())->toBe([]);
    Bus::assertNotDispatched(MaskImportJob::class);
})->with(['skip', 'resume'])->with([
    'nothing' => [[]],
    'not an id' => [['hold' => 'line-2']],
]);

it('refuses with its own code, and changes nothing, a skip from a page that showed an earlier hold, as when two people act on one hold', function () {
    $import = ($this->held)(['Ada Lovelace poison', 'Ada Lovelace poison too', 'Ada Lovelace healthy']);
    Bus::fake([MaskImportJob::class]);
    // Both people open the report while line 2 holds the import.
    $seen = holdOf($import);

    // The first skips line 2; the run after it holds the import at line 3.
    call($this->editor->token, 'POST', ($this->uri)($import, 'skip'), $seen)->assertOk();
    $this->bridge->script(['timed_out']);
    releaseMaskingLock($import);
    ($this->run)($import);
    $now = ($this->hold)($import);

    expect($now['mask_held_line'])->toBe(3);

    // The second presses Skip on the page that showed line 2.
    $other = actor(Role::Editor, $this->editor->workspace);
    call($other->token, 'POST', ($this->uri)($import, 'skip'), $seen)->assertStatus(409)->assertJsonPath('reason', HoldChanged::CODE);

    expect(($this->hold)($import))->toEqual($now)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(array_column(($this->audit)(), 'user_id'))->toBe([$this->editor->user->id]);
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
});

it('refuses a resume sent again for an earlier hold of the same line, and the new hold stays', function () {
    $import = ($this->held)(['Ada Lovelace poison']);
    Bus::fake([MaskImportJob::class]);
    $first = holdOf($import);

    call($this->editor->token, 'POST', ($this->uri)($import, 'resume'), $first)->assertOk();
    $this->bridge->script(['timed_out']);
    releaseMaskingLock($import);
    ($this->run)($import);
    $now = ($this->hold)($import);

    expect($now['mask_held_line'])->toBe(2);

    foreach (['resume', 'skip'] as $replayed) {
        call($this->editor->token, 'POST', ($this->uri)($import, $replayed), $first)->assertStatus(409)->assertJsonPath('reason', HoldChanged::CODE);
    }

    expect(($this->hold)($import))->toEqual($now)
        ->and((array) everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->first(['status', 'mask_retry_from']))->toBe(['status' => 'pending', 'mask_retry_from' => 1])
        ->and(count(($this->audit)()))->toBe(1);
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
});

it('lets only a member who may manage sources in the import\'s own workspace skip or resume', function (string $action) {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    $viewer = actor(Role::Viewer, $this->editor->workspace);
    $elsewhere = actor(Role::Owner);
    $before = ($this->hold)($import);
    $hold = holdOf($import);

    // A viewer of the workspace is refused; an owner of another workspace is told it does not exist, with its own workspace or this one in the address.
    call($viewer->token, 'POST', ($this->uri)($import, $action), $hold)->assertForbidden();
    call($elsewhere->token, 'POST', "api/v1/workspaces/{$elsewhere->workspace->id}/imports/{$import}/{$action}", $hold)->assertNotFound();
    call($elsewhere->token, 'POST', ($this->uri)($import, $action), $hold)->assertNotFound();

    expect(($this->hold)($import))->toEqual($before)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(($this->audit)())->toBe([]);
    Bus::assertNotDispatched(MaskImportJob::class);

    // An owner of the workspace may.
    call(actor(Role::Owner, $this->editor->workspace)->token, 'POST', ($this->uri)($import, $action), $hold)->assertOk();
})->with(['skip', 'resume']);

it('lets the lease and the import\'s lock decide when a skip races a run for the held row, so no row is both stored and quarantined', function () {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    call($this->editor->token, 'POST', ($this->uri)($import, 'resume'), holdOf($import))->assertOk();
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
        app(WorkspaceContext::class)->run($this->workspace, fn () => holdSkip($import, (string) holdOf($import)['hold'], $this->editor->user->id));
    });

    // A's answer for line 3 comes back, but A no longer holds the lease: B stored it, once.
    expect(($this->run)($import))->toBe([MaskingProcessor::DONE, 0])
        ->and($taken)->toBe([MaskingProcessor::DONE, 0])
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_skipped')->all())->toBe([true, false])
        ->and(everywhere('comments')->count())->toBe(1);

    // The other order: a resumed run has the held row with the bridge when a skip comes; nothing holds the import then, so the skip is refused and the run stores the row.
    $second = ($this->held)(['Grace Hopper poison']);
    $hold = (string) holdOf($second)['hold'];
    call($this->editor->token, 'POST', ($this->uri)($second, 'resume'), ['hold' => $hold])->assertOk();
    releaseMaskingLock($second);
    $this->bridge->script(['ok']);
    $this->transport->afterFirstSubmission(function () use ($second, $hold, &$refused): void {
        try {
            app(WorkspaceContext::class)->run($this->workspace, fn () => holdSkip($second, $hold, $this->editor->user->id));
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
    $hold = holdOf($import);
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
    $until = $began->copy()->addHours(config('imports.failed_upload_hours'))->toIso8601ZuluString();

    expect($shown['status'])->toBe('failed')
        ->and($shown['failure'])->toBe(ImportLifecycle::HELD_UNRESOLVED)
        ->and(importOf($this->editor, $import)->report)->toEqual(['reason' => ImportLifecycle::HELD_UNRESOLVED, 'held' => ['line' => 2, 'reason' => 'mask_timed_out', 'until' => $until]])
        ->and($shown['held'])->toBe(['id' => null, 'line' => 2, 'reason' => 'mask_timed_out', 'since' => null, 'until' => $until])
        ->and(importOf($this->editor, $import)->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);

    // Too late for a person now.
    call($this->editor->token, 'POST', ($this->uri)($import, 'skip'), $hold)->assertStatus(409);
})->with(['the clean-up', 'the scheduled resume']);

it('fails the import instead of acting when the hold ran out a second before, though no sweep has run yet', function (string $action) {
    $import = ($this->held)();
    Bus::fake([MaskImportJob::class]);
    $began = importOf($this->editor, $import)->mask_held_at;
    $hold = holdOf($import);

    $this->travelTo($began->copy()->addHours(config('imports.failed_upload_hours'))->addSecond());

    call($this->editor->token, 'POST', ($this->uri)($import, $action), $hold)->assertStatus(409)->assertJsonPath('reason', ImportLifecycle::HELD_UNRESOLVED);

    $after = importOf($this->editor, $import);

    // The failure was committed with the refusal: failed, the upload deleted, the row neither skipped nor tried again.
    expect($after->status->value)->toBe('failed')
        ->and($after->report['reason'])->toBe(ImportLifecycle::HELD_UNRESOLVED)
        ->and($after->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and((array) everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->first(['mask_retry_from', 'mask_skipped']))->toBe(['mask_retry_from' => 0, 'mask_skipped' => false])
        ->and(($this->audit)())->toBe([])
        ->and(everywhere('audit_log')->where('action', 'import.failed')->where('subject_id', $import)->count())->toBe(1);
    Bus::assertNotDispatched(MaskImportJob::class);
})->with(['skip', 'resume']);

it('refuses a hold whose fields are not all set together, or all empty, by constraint', function (array $fields) {
    $import = ($this->held)();
    $held = ($this->hold)($import);
    $partial = [];

    foreach (array_keys($held) as $field) {
        $partial[$field] = in_array($field, $fields, true) ? $held[$field] : null;
    }

    expect(fn () => DB::transaction(fn () => everywhere('imports')->where('id', $import)->update($partial)))->toThrow(QueryException::class)
        ->and(($this->hold)($import))->toEqual($held);
})->with(function (): array {
    $all = ['mask_hold_id', 'mask_held_line', 'mask_held_reason', 'mask_held_at'];
    $cases = [];

    // Every set of the four but none and all.
    for ($mask = 1; $mask < 15; $mask++) {
        $kept = array_values(array_filter($all, fn (string $field, int $index): bool => ($mask & (1 << $index)) !== 0, ARRAY_FILTER_USE_BOTH));
        $cases['only '.implode(', ', $kept)] = [$kept];
    }

    return $cases;
});

it('masks a later import\'s row of a key that a held row carries at once, and ends the held row on resume or skip, never sending it again', function (string $action) {
    $mapping = ['text' => 'comment', 'external_id' => 'ticket'];
    Bus::fake([MaskImportJob::class]);

    // Stored already: a duplicate as the file is read.
    $stored = importFile($this->editor, $this->source, "ticket,comment\n41,Ada Lovelace kept\n", $mapping);
    releaseMaskingLock($stored);
    ($this->run)($stored);
    $copy = importFile($this->editor, $this->source, "ticket,comment\n41,Ada Lovelace kept again\n", $mapping);

    expect(rowsOf($copy))->toBe([2 => ['duplicate', null]])
        ->and(importOf($this->editor, $copy)->status->value)->toBe('finished');

    // A row of the key a held row carries is not a duplicate of it: it is masked and stored, with nothing to wait for.
    $first = ($this->held)(['42,Ada Lovelace poison'], 'ticket,comment', $mapping);
    $second = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace again\n7,Grace Hopper\n", $mapping);

    expect(rowsOf($second))->toBe([2 => ['pending', null], 3 => ['pending', null]]);
    releaseMaskingLock($second);

    expect(($this->run)($second)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($second))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $second)->status->value)->toBe('finished')
        ->and(rowsOf($first))->toBe([2 => ['pending', null]]);
    $sent = $this->bridge->submissions();

    $key = everywhere('import_rows')->where('import_id', $second)->where('line_number', 2)->value('dedup_key');
    $kept = everywhere('comments')->where('dedup_key', $key)->first(['id', 'masked_text']);
    $heldRow = everywhere('import_rows')->where('import_id', $first)->value('id');

    // A row that needs no masking never waits for the model manifests, which cannot be read now.
    config(['masking.model_manifest_dir' => '']);
    call($this->editor->token, 'POST', ($this->uri)($first, $action), holdOf($first))->assertOk();
    releaseMaskingLock($first);

    expect(($this->run)($first)[0])->toBe(MaskingProcessor::DONE)
        ->and(importOf($this->editor, $first)->status->value)->toBe('finished')
        ->and(importOf($this->editor, $first)->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and($this->bridge->submissions())->toBe($sent)
        ->and(everywhere('comments')->where('dedup_key', $key)->get(['id', 'masked_text'])->all())->toEqual([$kept]);

    if ($action === 'resume') {
        // Resumed, the held row finds its key stored: a duplicate in its own report, not sent again.
        expect(rowsOf($first))->toBe([2 => ['duplicate', null]])
            ->and(importOf($this->editor, $first)->rows_duplicate)->toBe(1)
            ->and(($this->audit)())->toBe([['user_id' => $this->editor->user->id, 'action' => 'import.resumed', 'subject_type' => 'import', 'subject_id' => $first]]);

        return;
    }

    // Skipped, the held row is quarantined as skipped, and the other import's comment stays as it was.
    expect(rowsOf($first))->toBe([2 => ['quarantined', 'mask_timed_out']])
        ->and(everywhere('import_rows')->where('id', $heldRow)->value('mask_skipped'))->toBeTrue()
        ->and(importOf($this->editor, $first)->rows_duplicate)->toBe(0)
        ->and(($this->audit)())->toBe([['user_id' => $this->editor->user->id, 'action' => 'import.row_skipped', 'subject_type' => 'import_row', 'subject_id' => $heldRow]]);
})->with(['resume', 'skip']);

it('stores the rows of two imports with the same key in one workspace masked side by side once: the other is a duplicate in its report', function () {
    $mapping = ['text' => 'comment', 'external_id' => 'ticket'];
    Bus::fake([MaskImportJob::class]);
    $first = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace first\n", $mapping);
    $second = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace second\n", $mapping);
    $key = everywhere('import_rows')->where('import_id', $first)->value('dedup_key');

    expect(everywhere('import_rows')->where('import_id', $second)->value('dedup_key'))->toBe($key)
        ->and(rowsOf($first))->toBe([2 => ['pending', null]])
        ->and(rowsOf($second))->toBe([2 => ['pending', null]]);

    // While the first import's job is with the bridge, the second import is masked and stored whole.
    releaseMaskingLock($first);
    releaseMaskingLock($second);
    $this->transport->afterFirstSubmission(fn () => expect(($this->run)($second)[0])->toBe(MaskingProcessor::DONE));

    expect(($this->run)($first)[0])->toBe(MaskingProcessor::DONE);

    // Both were sent; the unique key under the workspace's lock kept one comment.
    expect($this->bridge->made())->toBe(2)
        ->and(rowsOf($second))->toBe([2 => ['stored', null]])
        ->and(rowsOf($first))->toBe([2 => ['duplicate', null]])
        ->and(importOf($this->editor, $first)->rows_duplicate)->toBe(1)
        ->and(importOf($this->editor, $first)->rows_new)->toBe(0)
        ->and(importOf($this->editor, $first)->status->value)->toBe('finished')
        ->and(importOf($this->editor, $second)->rows_duplicate)->toBe(0)
        ->and(everywhere('comments')->where('dedup_key', $key)->count())->toBe(1)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('stores the rows of two imports with the same key in two workspaces, each in its own', function () {
    $mapping = ['text' => 'comment', 'external_id' => 'ticket'];
    Bus::fake([MaskImportJob::class]);
    $other = actor(Role::Editor);
    $otherSource = sourceIn($other->workspace);
    $first = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace here\n", $mapping);
    $second = importFile($other, $otherSource, "ticket,comment\n42,Ada Lovelace there\n", $mapping);
    // Keys are keyed by workspace; the fixture gives both the same one, as a collision would.
    $key = everywhere('import_rows')->where('import_id', $first)->value('dedup_key');
    everywhere('import_rows')->where('import_id', $second)->update(['dedup_key' => $key]);
    releaseMaskingLock($first);
    releaseMaskingLock($second);

    expect(($this->run)($first)[0])->toBe(MaskingProcessor::DONE)
        ->and(app(WorkspaceContext::class)->run($other->workspace->id, fn (): array => app(MaskingProcessor::class)->run($second, microtime(true) + 30, microtime(true) + 50))[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($first))->toBe([2 => ['stored', null]])
        ->and(rowsOf($second))->toBe([2 => ['stored', null]])
        ->and(everywhere('comments')->where('dedup_key', $key)->orderBy('workspace_id')->pluck('workspace_id')->all())->toBe([$this->workspace, $other->workspace->id])
        ->and(importOf($other, $second)->rows_duplicate)->toBe(0);
});

it('lets an old tab\'s action after the current hold\'s deadline change nothing, and answers that the hold changed', function (string $action) {
    $import = ($this->held)(['Ada Lovelace poison']);
    Bus::fake([MaskImportJob::class]);
    $first = holdOf($import);

    // Another tab resumes; the run after it holds the import again, under a new hold.
    call($this->editor->token, 'POST', ($this->uri)($import, 'resume'), $first)->assertOk();
    $this->bridge->script(['timed_out']);
    releaseMaskingLock($import);
    ($this->run)($import);
    $now = ($this->hold)($import);

    expect($now['mask_hold_id'])->not->toBe($first['hold']);

    // Past the new hold's deadline, before any sweep, the first tab acts on the hold it showed.
    $this->travelTo(importOf($this->editor, $import)->mask_held_at->copy()->addHours(config('imports.failed_upload_hours'))->addSecond());
    call($this->editor->token, 'POST', ($this->uri)($import, $action), $first)->assertStatus(409)->assertJsonPath('reason', HoldChanged::CODE);

    expect(importOf($this->editor, $import)->status->value)->toBe('parsed')
        ->and(($this->hold)($import))->toEqual($now)
        ->and(importOf($this->editor, $import)->stored_name)->not->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and(everywhere('audit_log')->where('action', 'import.failed')->where('subject_id', $import)->count())->toBe(0)
        ->and(count(($this->audit)()))->toBe(1);
})->with(['skip', 'resume']);
