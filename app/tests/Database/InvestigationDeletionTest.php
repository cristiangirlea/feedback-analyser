<?php

use App\Enums\AgentRunStatus as Status;
use App\Imports\SourceDeletion;
use App\Investigations\Brief;
use App\Jobs\InvestigationJob;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\AgentRunToken;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Services\RunTokens;
use App\Support\WorkspaceLocks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->case = investigation();
    $this->base = 'api/v1/workspaces/'.$this->case->workspace->id;
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

it('cancels every live phase by a read or a theme and leaves unrelated work alone', function (string $why, string $phase) {
    $case = $this->case;
    $extra = sourceIn($case->workspace, 'Another file');
    $unrelated = themeIn($case->workspace, axis(1));
    $run = $case->run;
    $source = inWorkspace($case->workspace, function () use ($case, $run, $phase, $why, $extra, $unrelated) {
        $other = AgentRun::query()->create(['theme_id' => $unrelated, 'started_by' => $run->started_by, 'status' => Status::Running]);
        app(RunTokens::class)->issue($other);
        $id = Comment::query()->findOrFail($case->ids[0])->source_id;
        $delete = $why === 'read' ? $extra->id : $id;
        AgentRunSource::query()->create(['agent_run_id' => $other->id, 'source_id' => $why === 'read' ? $id : $extra->id]);
        if ($why === 'theme only') {
            Comment::query()->whereKey(array_slice($case->ids, 0, 2))->update(['source_id' => $extra->id]);
        }
        if ($why === 'read') {
            AgentRunSource::query()->create(['agent_run_id' => $run->id, 'source_id' => $delete]);
        }
        $run->status = $phase === 'resuming' ? Status::Running : Status::from($phase);
        if ($phase === 'resuming' || $phase === 'awaiting_approval') {
            expect(Brief::store($run, exampleBrief($case)))->toBe(Status::AwaitingApproval);
        }
        if ($phase === 'resuming') {
            $run->decision = 'approved';
            Draft::query()->update(['status' => 'approved', 'reviewer_id' => $run->started_by, 'reviewed_at' => now()]);
        }
        $run->save();
        foreach ([$run, $other] as $item) {
            asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$item->id]);
        }

        return $delete;
    });
    call($case->owner->token, 'DELETE', $this->base.'/sources/'.$source)->assertNoContent();
    inWorkspace($case->workspace, function () use ($run, $phase, $why) {
        expect($run->refresh()->status)->toBe(Status::Cancelled)
            ->and(AgentRunToken::query()->where('agent_run_id', $run->id)->whereNull('revoked_at')->count())->toBe(0)
            ->and(AgentRun::query()->whereKeyNot($run->id)->sole()->status)->toBe(Status::Running)
            ->and(AgentRunToken::query()->whereNull('revoked_at')->count())->toBe(1)
            ->and(asOwner()->scalar('select count(*) from public_checkpoints.checkpoints where run_id = ?', [$run->id]))->toBe(0)
            ->and(asOwner()->scalar('select count(*) from public_checkpoints.checkpoints'))->toBe(1);
        if ($phase === 'awaiting_approval' || $phase === 'resuming') {
            $draft = Draft::query()->sole();
            expect($draft->status)->toBe($phase === 'resuming' ? 'approved' : 'cancelled')
                ->and($draft->text)->toBe('Review deliveries')
                ->and($draft->brief['evidence'][0]['quote'])->toBe($why === 'theme and citations' ? null : 'Parcel North');
        }
    });
    expect(everywhere('audit_log')->where('action', 'investigation.cancelled')->where('subject_id', $run->id)->where('user_id', $run->started_by)->count())->toBe(1);
})->with(['read', 'theme only', 'theme and citations'])->with(['queued', 'running', 'awaiting_approval', 'resuming']);

it('records each source behind returned previews and full comments only once', function () {
    $case = $this->case;
    $source = sourceIn($case->workspace);
    $comment = commentIn($case->workspace, $source, 'Parcel again');
    invokeTool($case, 'get_comment', ['comment_id' => $comment->id])->assertOk();
    expect(everywhere('agent_run_sources')->pluck('source_id')->all())->toBe([$source->id]);
    invokeTool($case, 'search_comments', ['words' => 'Parcel'])->assertOk();
    invokeTool($case, 'search_comments')->assertOk();
    expect(everywhere('agent_run_sources')->where('agent_run_id', $case->run->id)->pluck('source_id')->all())
        ->toEqualCanonicalizing(everywhere('sources')->pluck('id')->all());
});

it('cancels a run that read the name of a related theme from another source', function (string $why) {
    $case = $this->case;
    $extra = sourceIn($case->workspace, 'Another file');
    inWorkspace($case->workspace, function () use ($case, $extra, $why) {
        if ($why === 'departed') {
            Theme::query()->findOrFail($case->other)->forceFill(['departed_source_ids' => [$extra->id]])->save();
        } else {
            $comment = commentIn($case->workspace, $extra, 'Slow');
            $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 4, 'masked_text' => 'Slow']);
            ThemeAssignment::query()->create(['segment_id' => $segment->id, 'theme_id' => $case->other, 'analysis_run_id' => AnalysisRun::query()->sole()->id]);
        }
    });
    $loops = [];
    DB::listen(function (QueryExecuted $query) use (&$loops) {
        if (str_starts_with($query->sql, 'select distinct "source_id" from "comments"')) {
            $loops[] = DB::scalar("select current_setting('enable_nestloop')");
        }
    });
    invokeTool($case, 'related_themes')->assertOk()->assertJsonCount(1, 'data');
    // The lookup reads every member of a theme, so it must not depend on row estimates.
    expect($loops)->toBe(['off']);
    expect(everywhere('agent_run_sources')->pluck('source_id')->all())->toContain($extra->id);
    asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$case->run->id]);
    call($case->owner->token, 'DELETE', $this->base.'/sources/'.$extra->id)->assertNoContent();
    expect(everywhere('agent_runs')->value('status'))->toBe('cancelled')
        ->and(asOwner()->scalar('select count(*) from public_checkpoints.checkpoints'))->toBe(0);
})->with(['member', 'departed']);

it('gives no related name when its source goes between the read and the record', function () {
    $case = $this->case;
    $extra = sourceIn($case->workspace, 'Another file');
    inWorkspace($case->workspace, function () use ($case, $extra) {
        Theme::query()->findOrFail($case->other)->forceFill(['named_by' => 'model', 'departed_source_ids' => [$extra->id], 'keywords' => [['term' => 'late', 'weight' => 1]]])->save();
    });
    $read = false;
    DB::listen(function ($query) use (&$read) {
        $read = $read || str_contains($query->sql, 'centre <=>');
    });
    Event::listen(TransactionCommitted::class, function () use (&$read, $case, $extra) {
        if ($read && DB::transactionLevel() === 0) {
            $read = false;
            DB::transaction(function () use ($case, $extra) {
                app(WorkspaceLocks::class)->workspace();
                app(SourceDeletion::class)->delete(Source::query()->lockForUpdate()->findOrFail($extra->id), $case->owner->user->id);
            });
        }
    });
    invokeTool($case, 'related_themes')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    expect(everywhere('sources')->where('id', $extra->id)->exists())->toBeFalse()
        ->and(everywhere('themes')->where('id', $case->other)->value('name'))->toBe('Unnamed theme')
        ->and(everywhere('agent_run_sources')->count())->toBe(0);
});

it('keeps final drafts and removes just the deleted quotes even when the last theme member goes', function (string $status) {
    $case = $this->case;
    $extra = sourceIn($case->workspace, 'Another file');
    $run = $case->run;
    $source = inWorkspace($case->workspace, function () use ($case, $run, $extra, $status) {
        Theme::query()->whereKey($case->merged)->delete();
        Theme::query()->whereKey($case->theme)->update(['named_by' => 'model', 'model_named' => true]);
        $run->status = Status::from($status);
        $run->decision = $status;
        $run->save();
        expect(Brief::store($run, exampleBrief($case)))->toBe(Status::AwaitingApproval);
        Draft::query()->update(['status' => $status, 'reviewer_id' => $run->started_by, 'reviewed_at' => now()]);
        Comment::query()->whereKey($case->ids[0])->update(['source_id' => $extra->id]);

        return Comment::query()->findOrFail($case->ids[1])->source_id;
    });
    $url = $this->base.'/investigations/'.$run->id;
    $read = fn () => call($case->owner->token, 'GET', $url)->assertOk();
    $when = $read()->json('data.draft.reviewed_at');
    $this->travel(2)->minutes();
    call($case->owner->token, 'DELETE', $this->base.'/sources/'.$extra->id)->assertNoContent();
    $read()->assertJsonPath('data.draft.lost_evidence', false)->assertJsonPath('data.draft.evidence.0.deleted', true)
        ->assertJsonPath('data.draft.evidence.0.quote', null)->assertJsonPath('data.draft.evidence.1.quote', 'Parcel North 1');
    call($case->owner->token, 'DELETE', $this->base.'/sources/'.$source)->assertNoContent();
    $read()->assertJsonPath('data.status', $status)->assertJsonPath('data.theme.name', 'Unnamed theme')
        ->assertJsonPath('data.draft.text', 'Review deliveries')->assertJsonPath('data.draft.reviewed_at', $when)
        ->assertJsonPath('data.draft.lost_evidence', true)->assertJsonPath('data.draft.evidence.1.deleted', true);
    expect(json_decode(everywhere('drafts')->value('brief'), true)['evidence'])->toBe([
        ['quote' => null, 'comment_id' => $case->ids[0]], ['quote' => null, 'comment_id' => $case->ids[1]],
    ]);
    if ($status === 'approved') {
        $download = call($case->owner->token, 'GET', $url.'/export?format=markdown')->assertOk()->getContent();
        expect(substr_count($download, 'source deleted'))->toBe(2);
        call($case->owner->token, 'GET', $url.'/export?format=json')->assertOk()->assertJsonPath('draft.evidence.0.deleted', true)
            ->assertJsonPath('draft.evidence.1.quote', null)->assertJsonPath('draft.evidence.1.note', 'source deleted')->assertJsonPath('draft.lost_evidence', true);
    }
})->with(['approved', 'rejected']);

it('discards the late analyst answer after source cancellation', function () {
    $case = $this->case;
    $stub = stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => exampleBrief($case)]);
    inWorkspace($case->workspace, function () use ($case, $stub) {
        $job = new InvestigationJob($case->workspace->id, $case->run->id);
        app()->call([$job, 'handle']);
        $stub->whileRunning = fn () => DB::transaction(function () use ($case) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete(Source::query()->lockForUpdate()->sole(), $case->owner->user->id);
        });
        test()->travel(10)->seconds();
        app()->call([$job, 'handle']);
        expect($stub->reads)->toBe(1)->and($case->run->refresh()->status)->toBe(Status::Cancelled)
            ->and(Draft::query()->exists())->toBeFalse()->and($case->run->analyst_job)->toBeNull()
            ->and(AgentRunToken::query()->whereNull('revoked_at')->exists())->toBeFalse();
    });
});

it('cancels a run whose theme lost the source member in an earlier edit', function () {
    $case = $this->case;
    $source = sourceIn($case->workspace, 'Moved away');
    inWorkspace($case->workspace, function () use ($case, $source) {
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->departed_source_ids = [$source->id];
        $theme->save();
    });
    call($case->owner->token, 'DELETE', $this->base.'/sources/'.$source->id)->assertNoContent();
    expect(everywhere('agent_runs')->value('status'))->toBe('cancelled')
        ->and(everywhere('agent_run_tokens')->whereNull('revoked_at')->count())->toBe(0);
});
