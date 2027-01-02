<?php

use App\Jobs\RetainCommentsJob;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/themes.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2028-03-30 20:30:00-04:00'));
    $this->owner = actor();
    $this->workspace = $this->owner->workspace;
    $this->base = 'api/v1/workspaces/'.$this->workspace->id;
    $this->save = fn ($months) => call($this->owner->token, 'PATCH', $this->base, ['retention_months' => $months]);
    $this->preview = fn ($months) => call($this->owner->token, 'GET', $this->base.'/retention/preview?months='.$months);
    $this->batch = fn () => inWorkspace($this->workspace, fn () => (new RetainCommentsJob($this->workspace->id))->handle());
});

it('accepts only whole retention months or null and audits changes alone', function () {
    call($this->owner->token, 'GET', $this->base)->assertOk()->assertJsonPath('data.retention_months', null);
    foreach (['1', '', ' ', 1.5, 0, -1, 121, false, true, [1]] as $bad) {
        ($this->save)($bad)->assertUnprocessable()->assertJsonValidationErrors('retention_months');
    }
    foreach (['', 'yes', 'null', 'true', '1.1', '0', '-1', '121', '1e1', '1&months[]=2'] as $bad) {
        ($this->preview)($bad)->assertUnprocessable()->assertJsonValidationErrors('months');
    }
    foreach ([1, 120, 120, null, null] as $months) {
        ($this->save)($months)->assertOk()->assertJsonPath('data.retention_months', $months);
    }
    $entries = everywhere('audit_log')->orderBy('id')->get();
    expect($entries)->toHaveCount(3);
    foreach ($entries as $entry) {
        expect([$entry->action, $entry->user_id, $entry->subject_type, $entry->subject_id])
            ->toBe(['workspace.retention_updated', $this->owner->user->id, 'workspace', $this->workspace->id]);
    }
    inWorkspace($this->workspace, function () {
        foreach ([0, -1, 121] as $bad) {
            expect(fn () => DB::transaction(fn () => Workspace::query()->whereKey($this->workspace->id)->update(['retention_months' => $bad])))
                ->toThrow(QueryException::class, '23514');
        }
    });
});

it('previews and expires strictly before the UTC month end using storage time only for undated comments', function () {
    $source = sourceIn($this->workspace);
    $make = fn ($date) => commentIn($this->workspace, $source, 'Old', attributes: ['commented_at' => $date])->id;
    $edge = $make('2028-02-29 00:00:00');
    $make('2028-02-28 23:59:59');
    $old = $make(null);
    $today = $make(null);
    inWorkspace($this->workspace, function () use ($old, $edge) {
        DB::statement("set local time zone 'Pacific/Auckland'");
        Comment::query()->whereKey([$edge, $old])->update(['created_at' => '2028-02-28 23:59:59']);
    });
    ($this->batch)();
    ($this->preview)(1)->assertExactJson(['data' => ['months' => 1, 'before' => '2028-02-29', 'count' => 2]]);
    expect(everywhere('comments')->count())->toBe(4)->and(everywhere('audit_log')->count())->toBe(0);
    ($this->save)(1)->assertOk();
    ($this->batch)();
    expect(everywhere('comments')->orderBy('id')->pluck('id')->all())->toBe([$edge, $today]);
    ($this->preview)(1)->assertJsonPath('data.count', 0);
});

it('previews the next check on either side of the scheduled time', function (string $now, string $day) {
    $this->travelTo(CarbonImmutable::parse('2028-05-14 '.$now, 'UTC'));
    $source = sourceIn($this->workspace);
    $ids = [];
    $edge = CarbonImmutable::parse('2028-04-'.$day, 'UTC');
    foreach ([-1, 0, 1] as $seconds) {
        $ids[] = commentIn($this->workspace, $source, 'Old', attributes: ['commented_at' => $edge->addSeconds($seconds)])->id;
    }
    ($this->preview)(1)->assertExactJson(['data' => ['months' => 1, 'before' => $edge->toDateString(), 'count' => 1]]);
    ($this->save)(1)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2028-05-'.$day.' 01:15', 'UTC'));
    ($this->batch)();
    expect(everywhere('comments')->orderBy('id')->pluck('id')->all())->toBe(array_slice($ids, 1));
})->with([['00:30', '14'], ['01:15', '15'], ['10:00', '15']]);

it('refuses a stale confirmation before saving any workspace changes', function (string $change) {
    $this->travelTo(CarbonImmutable::parse('2028-05-14 00:30', 'UTC'));
    $preview = ($this->preview)(1)->assertOk()->json('data');
    $confirm = fn ($shown) => call($this->owner->token, 'PATCH', $this->base, [
        'name' => 'Renamed', 'retention_months' => 1, 'retention_preview' => $shown,
    ]);
    if ($change === 'date') {
        $this->travel(1)->hour();
    } else {
        commentIn($this->workspace, sourceIn($this->workspace), 'Due', attributes: ['commented_at' => '2025-01-01']);
    }
    $confirm($preview)->assertConflict();
    call($this->owner->token, 'GET', $this->base)->assertJsonPath('data.retention_months', null)
        ->assertJsonPath('data.name', $this->workspace->name);
    expect(everywhere('audit_log')->count())->toBe(0);
    $fresh = ($this->preview)(1)->assertOk()->json('data');
    expect($fresh[$change === 'date' ? 'before' : 'count'])->not->toBe($preview[$change === 'date' ? 'before' : 'count']);
    $confirm($fresh)->assertOk()->assertJsonPath('data.retention_months', 1);
})->with(['date', 'count']);

it('rejects an incomplete preview or a different period', function () {
    $shown = ($this->preview)(1)->assertOk()->json('data');
    foreach ([[], ['months' => 2] + $shown, ['count' => '0'] + $shown, ['before' => 'invalid'] + $shown] as $bad) {
        call($this->owner->token, 'PATCH', $this->base, ['retention_months' => 1, 'retention_preview' => $bad])->assertUnprocessable();
    }
    expect(everywhere('audit_log')->count())->toBe(0);
});

it('keeps the original import when masking never stored the twin of a duplicate', function (string $failure) {
    config(['masking.retries' => 0, 'masking.texts_per_job' => 1]);
    stubBridge()->script([$failure, $failure]);
    $source = sourceIn($this->workspace);
    $file = "comment,ticket\nFirst,T-1\nSecond,T-1\n";
    $id = importFile($this->owner, $source, $file, ['text' => 'comment', 'external_id' => 'ticket']);
    releaseMaskingLock($id);
    maskImport($this->workspace->id, $id);
    if ($failure === 'timed_out') {
        upload($this->owner, $source, $file)->assertOk()->assertJsonPath('data.id', $id);
        call($this->owner->token, 'POST', $this->base.'/imports/'.$id.'/skip', holdOf($id))->assertOk();
        maskImport($this->workspace->id, $id);
    }
    expect(rowsOf($id))->toBe([2 => ['quarantined', $failure === 'refuse' ? 'mask_refused' : 'mask_timed_out'], 3 => ['duplicate', null]])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(everywhere('imports')->value('status'))->toBe('finished');
    upload($this->owner, $source, $file)->assertOk()->assertJsonPath('data.id', $id);
})->with(['refuse', 'timed_out']);

it('reimports an expired row from identical bytes without changing its earlier report', function () {
    stubBridge();
    $source = sourceIn($this->workspace);
    $file = "comment,date\nOldmarker,2020-03-01\nEvergreen,2028-03-30\n";
    $load = function () use ($source, $file) {
        $id = importFile($this->owner, $source, $file, ['text' => 'comment', 'date' => 'date']);
        maskImport($this->workspace->id, $id);

        return $id;
    };
    $first = $load();
    $report = fn ($id) => call($this->owner->token, 'GET', $this->base.'/imports/'.$id)->assertOk()->json('data.rows');
    $before = $report($first);
    expect($before['new'])->toBe(2);
    ($this->save)(1)->assertOk();
    ($this->batch)();
    expect($report($first))->toBe($before)
        ->and(everywhere('import_rows')->where('line_number', 2)->value('dedup_key'))->toBeNull()
        ->and(everywhere('comments')->pluck('masked_text')->all())->toBe(['Evergreen']);
    $second = $load();
    expect($second)->not->toBe($first)->and($report($second))->toMatchArray(['new' => 1, 'duplicate' => 1]);
    $id = everywhere('comments')->where('masked_text', 'Oldmarker')->value('id');
    call($this->owner->token, 'GET', $this->base.'/comments/'.$id)->assertOk()->assertJsonPath('data.import_id', $second);
    ($this->batch)();
    expect(everywhere('comments')->count())->toBe(1)->and($report($first))->toBe($before);
});

it('releases the fingerprint of an unfinished file whose duplicate came from an expired comment', function () {
    stubBridge();
    $source = sourceIn($this->workspace);
    $mapping = ['text' => 'comment', 'date' => 'date', 'external_id' => 'ticket'];
    $file = "comment,date,ticket\nFirst,2020-03-01,T-1\n";
    $first = importFile($this->owner, $source, $file, $mapping);
    maskImport($this->workspace->id, $first);
    $file .= "Second,2028-03-30,T-2\n";
    $second = importFile($this->owner, $source, $file, $mapping);
    expect(rowsOf($second))->toBe([2 => ['duplicate', null], 3 => ['pending', null]]);
    ($this->save)(1)->assertOk();
    ($this->batch)();
    upload($this->owner, $source, $file)->assertOk()->assertJsonPath('data.id', $second);
    maskImport($this->workspace->id, $second);
    expect(rowsOf($second))->toBe([2 => ['duplicate', null], 3 => ['stored', null]]);
    upload($this->owner, $source, $file)->assertCreated();
});

it('preserves a masking hold and pending rows until the import finishes', function () {
    config(['masking.retries' => 0, 'masking.texts_per_job' => 1]);
    $bridge = stubBridge();
    $bridge->script(['ok', 'timed_out']);
    $source = sourceIn($this->workspace);
    $file = "comment,date\nOldmarker,2020-03-01\nHeld,2028-03-30\nPending,2028-03-30\n";
    $id = importFile($this->owner, $source, $file, ['text' => 'comment', 'date' => 'date']);
    releaseMaskingLock($id);
    maskImport($this->workspace->id, $id);
    $hold = holdOf($id);
    $waiting = fn () => everywhere('import_rows')->where('status', 'pending')->orderBy('id')->get()->toJson();
    $before = $waiting();
    expect($hold['hold'])->not->toBeNull()->and(everywhere('comments')->count())->toBe(1);
    ($this->save)(1)->assertOk();
    ($this->batch)();
    expect(holdOf($id))->toBe($hold)->and($waiting())->toBe($before)->and(everywhere('comments')->count())->toBe(0);
    call($this->owner->token, 'POST', $this->base.'/imports/'.$id.'/resume', $hold)->assertSuccessful();
    maskImport($this->workspace->id, $id);
    expect(everywhere('comments')->count())->toBe(2);
    upload($this->owner, $source, $file)->assertCreated();
});

it('schedules retention once in the quiet hours', function () {
    Artisan::call('schedule:list');
    $schedule = Artisan::output();
    expect($schedule)->toMatch('/15\s+1\s+\*\s+\*\s+\*\s+php artisan retention:queue/')
        ->and(substr_count($schedule, 'retention:queue'))->toBe(1);
});

it('checks the newest surviving keyword match before searching the theme again', function () {
    $members = [];
    foreach (['2027-12-01', '2027-11-01', '2027-10-01', '2027-09-01'] as $date) {
        $segment = segmentIn($this->workspace, 'A parcel', axis(0));
        $members[] = $segment;
        inWorkspace($this->workspace, fn () => Comment::query()->whereKey(Segment::query()->findOrFail($segment)->comment_id)
            ->update(['commented_at' => $date]));
    }
    $theme = themeFrom($this->workspace, $members);
    ($this->save)(1)->assertOk();
    config(['retention.batch_size' => 1, 'queue.default' => 'database']);
    $searches = 0;
    DB::listen(function (QueryExecuted $query) use (&$searches) {
        if (str_contains($query->sql, 'from "segments" inner join "comments"')) {
            $searches++;
        }
    });
    foreach ([3, 2, 1] as $count) {
        ($this->batch)();
        inWorkspace($this->workspace, function () use ($theme, $members, $count) {
            expect($theme->refresh()->member_count)->toBe($count)
                ->and($theme->keyword_segment_ids)->toBe([$members[0]])
                ->and($theme->name)->toBe('parcel');
        });
        expect($searches)->toBe(1);
    }
});

it('keeps the comment when its theme refuses to lose the words', function (bool $empty) {
    $old = segmentIn($this->workspace, 'Parcel', axis(0));
    $members = $empty ? [$old] : [$old, segmentIn($this->workspace, 'Desk', axis(1))];
    $theme = themeFrom($this->workspace, $members);
    inWorkspace($this->workspace, fn () => Comment::query()->whereKey(Segment::query()->findOrFail($old)->comment_id)
        ->update(['commented_at' => '2020-01-01']));
    ($this->save)(1)->assertOk();
    if ($empty) {
        Theme::deleting(fn () => false);
    } else {
        Theme::saving(fn () => false);
    }
    expect($this->batch)->toThrow(LogicException::class, $empty ? 'The empty theme could not be removed.' : 'The theme words could not be updated.');
    inWorkspace($this->workspace, function () use ($members, $theme) {
        expect(Comment::query()->count())->toBe(count($members))
            ->and($theme->refresh()->member_count)->toBe(count($members))->and($theme->name)->toBe('parcel');
    });
    expect(everywhere('audit_log')->where('action', 'comments.expired')->exists())->toBeFalse();
})->with(['empty' => [true], 'mixed' => [false]]);

it('releases the file when a duplicate expires between a running import chunk and the end of parsing', function () {
    stubBridge();
    $source = sourceIn($this->workspace);
    $mapping = ['text' => 'comment', 'date' => 'date', 'external_id' => 'ticket'];
    $first = importFile($this->owner, $source, "comment,date,ticket\nFirst,2020-03-01,T-1\n", $mapping);
    maskImport($this->workspace->id, $first);
    ($this->save)(1)->assertOk();

    config(['queue.default' => 'database', 'imports.batch_rows' => 1, 'imports.job_seconds' => 0]);
    $file = "comment,date,ticket\nAgain,2020-03-01,T-1\n";
    $id = importFile($this->owner, $source, $file, $mapping);
    expect(workUntilEmpty(['--max-jobs' => 1]))->toBe(0)
        ->and(rowsOf($id))->toBe([2 => ['duplicate', null]])
        ->and(importOf($this->owner, $id)->status->value)->toBe('running');
    ($this->batch)();
    expect(everywhere('comments')->count())->toBe(0);
    upload($this->owner, $source, $file)->assertOk()->assertJsonPath('data.id', $id);
    expect(workUntilEmpty())->toBe(0)
        ->and(importOf($this->owner, $id)->status->value)->toBe('finished');
    upload($this->owner, $source, $file)->assertCreated();
});
