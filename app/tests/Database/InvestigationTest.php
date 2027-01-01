<?php

use App\Enums\AgentRunStatus as Status;
use App\Enums\Role;
use App\Investigations\Brief;
use App\Investigations\Investigations;
use App\Jobs\InvestigationJob;
use App\Models\AgentRun;
use App\Models\AgentRunToken;
use App\Models\Alert;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Services\RunTokens;
use App\Themes\Mentions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\BridgeException;

require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->case = investigation();
    $this->travelTo(now()->startOfSecond());
    $this->logs = [];
    Event::listen(MessageLogged::class, function ($event) {
        $this->logs[] = [$event->message, $event->context];
    });
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

function beginInvestigation(object $case): AgentRun
{
    $case->run->delete();

    return app(Investigations::class)->start(Theme::query()->findOrFail($case->theme), $case->owner->user, Alert::query()->sole());
}

function followRun(AgentRun $run, int $seconds = 11): void
{
    test()->travelTo(now()->addSeconds($seconds));
    app()->call([new InvestigationJob($run->workspace_id, $run->id), 'handle']);
    $run->refresh();
}

function noCredential(string $token, array $logs): void
{
    $bytes = json_encode([DB::table('jobs')->get(), DB::table('failed_jobs')->get(), $logs], JSON_THROW_ON_ERROR);
    foreach ([$token, substr($token, -48)] as $secret) {
        expect(str_contains($bytes, $secret))->toBeFalse();
    }
}

it('queues the ids, pauses with checked evidence and resumes without a credential', function (string $decision) {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $decision) {
        $brief = exampleBrief($case);
        $stub = stubAnalyst(function ($input) use ($brief) {
            expect(DB::transactionLevel())->toBe(0);
            if (isset($input['token'])) {
                return ['outcome' => 'awaiting_approval', 'brief' => $brief];
            }

            return $input['decision'] === 'approved' ? ['outcome' => 'approved', 'brief' => ['text' => $input['text']] + $brief] : ['outcome' => 'rejected'];
        });
        $run = beginInvestigation($case);
        expect($run->status)->toBe(Status::Queued)->and(DB::table('jobs')->count())->toBe(1)
            ->and(AgentRunToken::query()->count())->toBe(0)
            ->and(fn () => app(Investigations::class)->start(Theme::query()->findOrFail($case->theme), $case->owner->user))->toThrow(HttpResponseException::class);
        $job = unserialize(json_decode(DB::table('jobs')->value('payload'), true)['data']['command']);
        expect([$job->workspaceId, $job->runId])->toBe([$case->workspace->id, $run->id]);

        followRun($run);
        $secret = $stub->inputs[0]['token'];
        expect($run->status)->toBe(Status::Running)->and($run->deadline)->not->toBeNull()
            ->and($run->analyst_job)->not->toBeNull()->and($stub->reads)->toBe(0)
            ->and($stub->inputs[0]['alert_week'])->toBe('2026-01-05')
            ->and(app(RunTokens::class)->resolve($secret)?->agent_run_id)->toBe($run->id);
        $stub->whileRunning = fn () => expect(DB::transactionLevel())->toBe(0);
        followRun($run);
        $draft = Draft::query()->sole();
        expect($run->status)->toBe(Status::AwaitingApproval)->and($draft->status)->toBe('pending')
            ->and($draft->brief['changed'])->toBe($brief['changed'])->and($draft->evidence_ids)->toBe(array_slice($case->ids, 0, 2))
            ->and(app(RunTokens::class)->resolve($secret))->toBeNull();
        app(Investigations::class)->resume($run, $decision, $case->owner->user, 1);
        followRun($run);
        expect($stub->inputs[1])->toBe(['run_id' => $run->id, 'decision' => $decision] + ($decision === 'approved' ? ['text' => $brief['text']] : []));
        expect(AgentRunToken::query()->whereNull('revoked_at')->count())->toBe(0);
        followRun($run);
        expect($run->status->value)->toBe($decision)->and($draft->refresh()->reviewer_id)->toBe($case->owner->user->id);
        $log = AuditEntry::query()->where('subject_type', 'agent_run')->orderBy('id')->get();
        expect($log->pluck('action')->all())->toBe(['investigation.queued', 'investigation.running', 'investigation.awaiting_approval', 'investigation.'.($decision === 'approved' ? 'approve' : 'reject'), 'investigation.'.$decision])
            ->and($log->pluck('user_id')->all())->toBe([$case->owner->user->id, null, null, $case->owner->user->id, null]);
        noCredential($secret, $this->logs);
    });
})->with(['approved', 'rejected']);

it('checks every transition and the database vocabulary', function () {
    $allowed = [
        'queued' => ['running', 'failed', 'cancelled'],
        'running' => ['awaiting_approval', 'approved', 'rejected', 'not_enough_evidence', 'stopped', 'failed', 'cancelled'],
        'awaiting_approval' => ['running', 'cancelled'],
    ];
    $constraint = DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conrelid='agent_runs'::regclass and conname='investigation_status'");
    preg_match_all("/'([a-z_]+)'/", $constraint, $names);
    expect($names[1])->toBe(array_column(Status::cases(), 'value'));
    foreach (Status::cases() as $from) {
        foreach (Status::cases() as $to) {
            expect($from->permits($to))->toBe(in_array($to->value, $allowed[$from->value] ?? [], true));
        }
    }
    inWorkspace($this->case->workspace, function () {
        foreach ([['failed', null], ['running', 'error'], ['stopped', 'Free text'], ['unknown', null]] as [$status, $reason]) {
            expect(fn () => DB::update('update agent_runs set status=?, reason=?', [$status, $reason]))->toThrow(QueryException::class);
        }
        expect(fn () => DB::transaction(fn () => app(Investigations::class)->move($this->case->run, Status::Queued)))->toThrow(LogicException::class);
    });
});

it('maps terminal answers to codes only', function (array|string $answer, string $status, ?string $reason) {
    inWorkspace($this->case->workspace, function () use ($answer, $status, $reason) {
        $stub = stubAnalyst(fn () => $answer);
        $run = beginInvestigation($this->case);
        followRun($run);
        followRun($run);
        expect([$run->status->value, $run->reason])->toBe([$status, $reason])
            ->and(AgentRunToken::query()->whereNull('revoked_at')->exists())->toBeFalse();
        if (isset($stub->inputs[0])) {
            noCredential($stub->inputs[0]['token'], $this->logs);
        }
    });
})->with([
    [['outcome' => 'not_enough_evidence'], 'not_enough_evidence', null],
    [['outcome' => 'stopped', 'reason' => 'tool_calls'], 'stopped', 'tool_calls'],
    [['outcome' => 'stopped', 'reason' => 'steps'], 'stopped', 'steps'],
    [['outcome' => 'stopped', 'reason' => 'tokens'], 'stopped', 'tokens'],
    [['outcome' => 'failed', 'reason' => 'model_not_configured'], 'failed', 'model_not_configured'],
    [['outcome' => 'failed', 'reason' => 'Private words'], 'failed', 'invalid_answer'],
    [['outcome' => 'approved'], 'failed', 'invalid_answer'],
    ['failed', 'failed', 'analyst_failed'], ['refuse', 'failed', 'analyst_refused'],
]);

it('counts only cut off jobs and replaces their tokens', function (array|string $first, int $charged) {
    config(['agent.continuations' => 1]);
    inWorkspace($this->case->workspace, function () use ($first, $charged) {
        $steps = [$first, ['outcome' => 'unfinished'], ['outcome' => 'unfinished']];
        $stub = stubAnalyst(function () use (&$steps) {
            return array_shift($steps);
        });
        $run = beginInvestigation($this->case);
        followRun($run);
        if ($first !== 'busy') {
            followRun($run);
        }
        expect($run->continuations)->toBe($charged)->and($run->analyst_job)->toBeNull();
        for ($i = 0; $i < 4; $i++) {
            followRun($run);
        }
        expect($run->reason)->toBe('continuations_exhausted')
            ->and(count(array_unique(array_column($stub->inputs, 'token'))))->toBe(count($stub->inputs))
            ->and(AgentRunToken::query()->whereNull('revoked_at')->exists())->toBeFalse();
        foreach ($stub->inputs as $input) {
            noCredential($input['token'], $this->logs);
        }
    });
})->with([['busy', 0], [['outcome' => 'busy'], 0], ['unknown', 1], ['crashed', 1], ['timed_out', 1], [['outcome' => 'unfinished'], 1]]);

it('keeps the reason of an outage that outlasts the continuations', function (string $reason) {
    config(['agent.continuations' => 1]);
    inWorkspace($this->case->workspace, function () use ($reason) {
        stubAnalyst(fn () => ['outcome' => 'unfinished', 'reason' => $reason]);
        $run = beginInvestigation($this->case);
        followRun($run);
        followRun($run);
        expect($run->continuations)->toBe(1)->and($run->status)->toBe(Status::Running);
        followRun($run);
        followRun($run);
        expect($run->reason)->toBe($reason === 'Private words' ? 'continuations_exhausted' : $reason);
    });
})->with(['tools_unreachable', 'model_unreachable', 'model_busy', 'database_unreachable', 'Private words']);

it('asks once after the deadline, for an answer that was waiting', function (array|string $answer, string $status, int $charged) {
    inWorkspace($this->case->workspace, function () use ($answer, $status, $charged) {
        $stub = stubAnalyst(fn () => $answer);
        $run = beginInvestigation($this->case);
        followRun($run);
        followRun($run, 310);
        expect([$stub->reads, $run->status->value, $run->continuations])->toBe([1, $status, $charged]);
    });
})->with([[['outcome' => 'not_enough_evidence'], 'not_enough_evidence', 0], ['slow', 'running', 1]]);

it('ends a run nothing follows any more when its theme is started again', function () {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case) {
        $run = beginInvestigation($case);
        DB::table('jobs')->delete();
        $again = fn () => app(Investigations::class)->start(Theme::query()->findOrFail($case->theme), $case->owner->user);
        expect($again)->toThrow(HttpResponseException::class);
        $this->travel(1801)->seconds();
        expect($again()->status)->toBe(Status::Queued)
            ->and([$run->refresh()->status, $run->reason])->toBe([Status::Failed, 'age_limit']);
    });
});

it('carries a decision through a busy analyst, a lost answer and the age limit', function (string $event) {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $event) {
        $steps = $event === 'busy' ? ['busy'] : [];
        $stub = stubAnalyst(function ($input) use ($case, &$steps) {
            return isset($input['token']) ? ['outcome' => 'awaiting_approval', 'brief' => exampleBrief($case)] : (array_shift($steps) ?? ['outcome' => 'rejected']);
        });
        $run = beginInvestigation($case);
        followRun($run);
        followRun($run);
        app(Investigations::class)->resume($run, 'rejected', $case->owner->user, 1);
        if ($event === 'lost') {
            $stub->afterSubmit = fn () => throw new BridgeException('lost', 'transport_error');
        }
        foreach (['busy' => [11, 11, 11], 'lost' => [11, 310, 11, 11], 'age' => [1801]][$event] as $seconds) {
            followRun($run, $seconds);
        }
        expect([$run->status->value, $run->reason])->toBe($event === 'age' ? ['failed', 'age_limit'] : ['rejected', null])
            ->and($run->continuations)->toBe($event === 'lost' ? 1 : 0)
            ->and(Draft::query()->sole()->status)->toBe('rejected');
    });
})->with(['busy', 'lost', 'age']);

it('refuses a new draft citing a comment of another theme', function () {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case) {
        $case->run->theme_id = $case->other;
        expect(Brief::problem($case->run, exampleBrief($case)))->toBe(['code' => 'invalid_quote', 'index' => 1]);
    });
});

it('drops a citation whose comment left the theme during the run', function (int $moved) {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $moved) {
        $ids = Mentions::matching($case->theme, null)->distinct()->orderBy('comment_id')->pluck('comment_id')->all();
        expect($ids)->toHaveCount(3);
        $brief = exampleBrief($case);
        $brief['evidence'] = array_map(fn (int $id) => ['comment_id' => $id, 'quote' => mb_substr(Comment::query()->findOrFail($id)->masked_text, 0, 200)], $ids);
        stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => $brief]);
        $run = beginInvestigation($case);
        followRun($run);
        $segments = Segment::query()->whereIn('comment_id', array_slice($ids, 0, $moved))->select('id');
        ThemeAssignment::query()->whereIn('segment_id', $segments)->where('theme_id', $case->theme)->delete();
        followRun($run);
        expect($run->status)->toBe($moved === 1 ? Status::AwaitingApproval : Status::NotEnoughEvidence)->and($run->reason)->toBeNull();
        if ($moved === 1) {
            $draft = Draft::query()->sole();
            expect($draft->evidence_ids)->toBe(array_slice($ids, 1))->and(array_column($draft->brief['evidence'], 'comment_id'))->toBe(array_slice($ids, 1));
        } else {
            expect(Draft::query()->count())->toBe(0);
        }
    });
})->with([1, 2, 3]);

it('keeps the disagreement flag with the draft', function (bool $doubt) {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $doubt) {
        stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => ['doubt' => $doubt] + exampleBrief($case)]);
        $run = beginInvestigation($case);
        followRun($run);
        followRun($run);
        expect($run->status)->toBe(Status::AwaitingApproval)
            ->and(Draft::query()->sole()->brief['doubt'])->toBe($doubt);
    });
})->with([true, false]);

it('waits out a lost submission before replacing it', function (bool $death) {
    inWorkspace($this->case->workspace, function () use ($death) {
        $stub = stubAnalyst(fn () => ['outcome' => 'not_enough_evidence']);
        $stub->afterSubmit = function () use ($death) {
            throw $death ? new RuntimeException('worker stopped') : new BridgeException('lost', 'transport_error');
        };
        $run = beginInvestigation($this->case);
        if ($death) {
            expect(fn () => followRun($run))->toThrow(RuntimeException::class, 'worker stopped');
        } else {
            followRun($run);
        }
        followRun($run, 95);
        expect($stub->inputs)->toHaveCount(1)->and($run->deadline)->not->toBeNull()->and($run->analyst_job)->toBeNull();
        followRun($run, 220);
        expect($run->continuations)->toBe(1)->and(app(RunTokens::class)->resolve($stub->inputs[0]['token']))->toBeNull();
        followRun($run);
        followRun($run);
        expect($stub->inputs)->toHaveCount(2)->and($run->status)->toBe(Status::NotEnoughEvidence);
        noCredential($stub->inputs[0]['token'], $this->logs);
    });
})->with([true, false]);

it('keeps duplicate looks, removed members and deleted themes out of results', function (string $event) {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $event) {
        $stub = stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => exampleBrief($case)]);
        $run = beginInvestigation($case);
        followRun($run);
        $stub->whileRunning = function () use ($case, $event, $run) {
            match ($event) {
                'member' => Membership::query()->delete(),
                'theme' => Theme::query()->whereKey($case->theme)->delete(),
                'look' => expect(asOwner()->scalar('select pg_try_advisory_lock(?::bigint)', [-$run->id]))->toBeFalse(),
            };
        };
        if ($event === 'theme') {
            app()->call([new InvestigationJob($run->workspace_id, $run->id), 'handle']);
            test()->travel(12)->seconds();
            app()->call([new InvestigationJob($run->workspace_id, $run->id), 'handle']);
            expect(AgentRun::query()->exists())->toBeFalse();
        } else {
            followRun($run);
            followRun($run);
            expect($event === 'member' ? $run->reason : $run->status->value)->toBe($event === 'member' ? 'starter_removed' : 'awaiting_approval');
        }
        expect($stub->reads)->toBe(1)->and(Draft::query()->count())->toBe($event === 'look' ? 1 : 0);
    });
})->with(['member', 'theme', 'look']);

it('bounds busy time and refuses an active duplicate at the database', function () {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case) {
        stubAnalyst(fn () => 'busy');
        $run = beginInvestigation($case);
        expect(fn () => AgentRun::query()->create(['theme_id' => $run->theme_id, 'started_by' => $run->started_by, 'status' => Status::Running]))->toThrow(QueryException::class);
        followRun($run);
        followRun($run, 1801);
        expect($run->reason)->toBe('age_limit')->and($run->continuations)->toBe(0);
    });
});

it('rejects a changed, deleted or foreign quotation and malformed briefs', function () {
    $other = investigation('South');
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case, $other) {
        $brief = exampleBrief($case);
        $run = beginInvestigation($case);
        foreach ([
            ['extra' => 1], ['text' => '[Help](/support)'], ['text' => 'tel:1234'], ['changed' => ''], ['text' => "bad\u{200b}"], ['type' => 'send'],
            ['cause_guess' => 'a@b.test'], ['text' => 'https://example.invalid'], ['text' => str_repeat('a', 1201)],
            ['figures' => ['mentions' => -1]], ['evidence' => [$brief['evidence'][0], $brief['evidence'][0]]],
            ['evidence' => [$brief['evidence'][0], ['comment_id' => $case->ids[1], 'quote' => 'parcel North']]],
            ['doubt' => null],
            ['doubt' => 1],
            ['doubt' => 'false'],
            ['evidence' => [$brief['evidence'][0], ['comment_id' => $other->ids[1], 'quote' => 'Parcel South']]],
        ] as $patch) {
            expect(Brief::store($run, $patch + $brief))->toBe(Status::Failed);
        }
        stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => $brief]);
        followRun($run);
        Comment::query()->whereKey($case->ids[1])->delete();
        followRun($run);
        expect($run->reason)->toBe('invalid_answer')->and(Draft::query()->count())->toBe(0);
    });
});

it('keeps paragraphs, ordinary words and a quote as it was written', function () {
    $case = $this->case;
    inWorkspace($case->workspace, function () use ($case) {
        $run = beginInvestigation($case);
        $quote = "Late again \u{2764}\u{fe0f}\nsee shop.example";
        DB::update('update comments set masked_text = ? where id = ?', [$quote.'.', $case->ids[0]]);
        $brief = exampleBrief($case);
        $brief['evidence'][0]['quote'] = $quote;
        $brief['text'] = "Hello,\n\nHotel: we checked. The data: two parcels. Profile:done.";
        expect(Brief::store($run, ['changed' => "Two\nlines"] + $brief))->toBe(Status::Failed)
            ->and(Brief::store($run, $brief))->toBe(Status::AwaitingApproval);
        $draft = Draft::query()->sole();
        expect($draft->text)->toBe($brief['text'])->and($draft->brief['evidence'][0]['quote'])->toBe($quote);
    });
});

it('finishes an approval after the person who started the run has left', function () {
    $case = $this->case;
    $editor = actor(Role::Editor, $case->workspace);
    inWorkspace($case->workspace, function () use ($case, $editor) {
        $brief = exampleBrief($case);
        stubAnalyst(fn ($input) => isset($input['token'])
            ? ['outcome' => 'awaiting_approval', 'brief' => $brief]
            : ['outcome' => 'approved', 'brief' => ['text' => $input['text']] + $brief]);
        $run = beginInvestigation($case);
        followRun($run);
        followRun($run);
        Membership::query()->where('user_id', $case->owner->user->id)->delete();
        app(Investigations::class)->resume($run, 'approved', $editor->user, 1);
        followRun($run);
        followRun($run);
        expect([$run->status, $run->reason])->toBe([Status::Approved, null]);
    });
});

it('gives the analyst only its own row rights', function () {
    $role = config('database.connections.pgsql.username').'_analyst';
    $owner = asOwner();
    $rights = $owner->selectOne('select not (rolsuper or rolcreatedb or rolcreaterole or rolreplication or rolbypassrls) as bounded,
        not exists (select from pg_auth_members where member=r.oid) as alone from pg_roles r where rolname=?', [$role]);
    expect($rights->bounded && $rights->alone)->toBeTrue();
    foreach (['public', 'public_checkpoints'] as $schema) {
        expect($owner->scalar("select has_schema_privilege(?, ?, 'create')", [$role, $schema]))->toBeFalse();
    }
    expect($owner->scalar("select count(*) from pg_class where relnamespace='public'::regnamespace and relkind in ('r','v','p')
        and (has_table_privilege(?,oid,'select,insert,update,delete,truncate,references,trigger') or has_any_column_privilege(?,oid,'select,insert,update,references'))", [$role, $role]))->toBe(0)
        ->and($owner->scalar("select count(*) from pg_proc where pronamespace in ('public'::regnamespace,'public_checkpoints'::regnamespace) and prosecdef and has_function_privilege(?,oid,'execute')", [$role]))->toBe(0)
        ->and(DB::scalar("select has_schema_privilege('public_checkpoints','usage')"))->toBeFalse();
});

it('cascades all checkpoint rows and refuses a late write', function (string $event) {
    $case = $this->case;
    $owner = asOwner();
    $id = $case->run->id;
    $insert = fn () => $owner->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$id]);
    $insert();
    $owner->insert("insert into public_checkpoints.checkpoint_blobs (thread_id,channel,version,type) values (?, 'a','b','json')", [$id]);
    $owner->insert("insert into public_checkpoints.checkpoint_writes (thread_id,checkpoint_id,task_id,idx,channel,blob) values (?, 'a','b',1,'run','{}')", [$id]);
    inWorkspace($case->workspace, function () use ($event, $case) {
        match ($event) {
            'theme' => Theme::query()->whereKey($case->theme)->delete(),
            'workspace' => Workspace::query()->whereKey($case->workspace->id)->delete(),
            'run' => $case->run->delete(),
            'final' => DB::transaction(fn () => app(Investigations::class)->move(AgentRun::query()->lockForUpdate()->findOrFail($case->run->id), Status::Failed, 'queue_failed')),
        };
    });
    foreach (['checkpoint_writes', 'checkpoint_blobs', 'checkpoints'] as $table) {
        expect($owner->scalar("select count(*) from public_checkpoints.{$table}"))->toBe(0);
    }
    expect($insert)->toThrow(QueryException::class);
})->with(['run', 'theme', 'workspace', 'final']);

it('keeps the submitted credential out of a real failed job and logs', function () {
    $stub = stubAnalyst(fn () => 'slow');
    $stub->afterSubmit = function () {
        throw new RuntimeException('worker stopped');
    };
    $run = inWorkspace($this->case->workspace, fn () => beginInvestigation($this->case));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0]);
    expect(DB::table('failed_jobs')->count())->toBe(1);
    inWorkspace($this->case->workspace, function () use ($stub, $run) {
        expect($run->refresh()->reason)->toBe('queue_failed')
            ->and(AgentRunToken::query()->whereNull('revoked_at')->count())->toBe(0);
        noCredential($stub->inputs[0]['token'], $this->logs);
    });
});

it('refuses a changed text in a returned approval', function () {
    inWorkspace($this->case->workspace, function () {
        $brief = exampleBrief($this->case);
        $changed = $brief;
        $changed['text'] = 'Unapproved replacement';
        stubAnalyst(fn ($input) => isset($input['token'])
            ? ['outcome' => 'awaiting_approval', 'brief' => $brief]
            : ['outcome' => 'approved', 'brief' => $changed]);
        $run = beginInvestigation($this->case);
        followRun($run);
        followRun($run);
        app(Investigations::class)->resume($run, 'approved', $this->case->owner->user, 1);
        followRun($run);
        followRun($run);
        expect($run->reason)->toBe('invalid_answer');
    });
});

it('expires the credential even when polling stops', function (int $age) {
    config(['agent.max_age_seconds' => $age]);
    $stub = stubAnalyst(fn () => 'slow');
    $run = inWorkspace($this->case->workspace, function () {
        $run = beginInvestigation($this->case);
        followRun($run);

        return $run;
    });
    $token = $stub->inputs[0]['token'];
    expect(app(RunTokens::class)->resolve($token))->not->toBeNull();
    $this->travel(min(310, $age))->seconds();
    $this->withToken($token)->postJson('/internal/v1/tools/theme_stats', ['theme_id' => $run->theme_id])->assertUnauthorized();
})->with([30, 1800]);

it('preserves a contended poll on the database queue', function () {
    $stub = stubAnalyst(fn () => ['outcome' => 'not_enough_evidence']);
    $run = inWorkspace($this->case->workspace, fn () => beginInvestigation($this->case));
    $work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
    $work();
    $this->travel(5)->seconds();
    asOwner()->scalar('select pg_advisory_lock(?::bigint)', [-$run->id]);
    try {
        $work();
        expect($stub->reads)->toBe(0)->and(DB::table('jobs')->count())->toBe(1);
    } finally {
        asOwner()->scalar('select pg_advisory_unlock(?::bigint)', [-$run->id]);
    }
    $this->travel(11)->seconds();
    $work();
    inWorkspace($this->case->workspace, function () use ($stub, $run) {
        expect($run->refresh()->status)->toBe(Status::NotEnoughEvidence)->and($stub->reads)->toBe(1);
    });
});

it('recovers a reserved job when its worker disappears mid submission', function () {
    $stub = stubAnalyst(fn () => ['outcome' => 'not_enough_evidence']);
    $stub->afterSubmit = fn () => throw new RuntimeException('worker stopped');
    $run = inWorkspace($this->case->workspace, fn () => beginInvestigation($this->case));
    $queue = app('queue')->connection('database');
    $job = $queue->pop();
    expect(fn () => inWorkspace($this->case->workspace, fn () => $job->fire()))->toThrow(RuntimeException::class, 'worker stopped');
    expect($queue->pop())->toBeNull();
    $this->travel(95)->seconds();
    $work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0])->assertSuccessful();
    $work();
    expect($stub->inputs)->toHaveCount(1)->and(DB::table('jobs')->count())->toBe(1);
    foreach ([220, 11, 5] as $seconds) {
        $this->travel($seconds)->seconds();
        $work();
    }
    inWorkspace($this->case->workspace, function () use ($run, $stub) {
        expect($stub->inputs)->toHaveCount(2)->and($run->refresh()->status)->toBe(Status::NotEnoughEvidence);
        noCredential($stub->inputs[0]['token'], $this->logs);
    });
});

it('refuses echoed credentials in generated fields', function (string $field) {
    inWorkspace($this->case->workspace, function () use ($field) {
        $brief = exampleBrief($this->case);
        $stub = stubAnalyst(fn ($input) => ['outcome' => 'awaiting_approval', 'brief' => ($field === 'secret' ? ['text' => substr($input['token'], -48)] : [$field => $input['token']]) + $brief]);
        $run = beginInvestigation($this->case);
        followRun($run);
        followRun($run);
        expect($run->reason)->toBe('invalid_answer')->and(Draft::query()->exists())->toBeFalse();
        noCredential($stub->inputs[0]['token'], $this->logs);
    });
})->with(['text', 'changed', 'cause_guess', 'secret']);

it('checks editors, alert ownership and stale decisions', function () {
    $case = $this->case;
    $viewer = actor(Role::Viewer, $case->workspace);
    $other = investigation('South');
    $foreign = inWorkspace($other->workspace, fn () => Theme::query()->findOrFail($other->theme));
    inWorkspace($case->workspace, function () use ($case, $viewer, $foreign) {
        $runs = app(Investigations::class);
        $theme = Theme::query()->findOrFail($case->other);
        expect(fn () => $runs->start($theme, $viewer->user))->toThrow(AuthorizationException::class)
            ->and(fn () => $runs->start($foreign, $case->owner->user))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $runs->start($theme, $case->owner->user, Alert::query()->sole()))->toThrow(ModelNotFoundException::class);
        stubAnalyst(fn () => ['outcome' => 'awaiting_approval', 'brief' => exampleBrief($case)]);
        $run = beginInvestigation($case);
        followRun($run);
        followRun($run);
        expect(fn () => $runs->resume($run, 'rejected', $viewer->user, 1))->toThrow(AuthorizationException::class)
            ->and(fn () => $runs->resume($run, 'approved', $case->owner->user, 2))->toThrow(HttpResponseException::class);
        expect($run->refresh()->status)->toBe(Status::AwaitingApproval);
        $runs->resume($run, 'rejected', $case->owner->user, 1);
        expect(fn () => $runs->resume($run, 'rejected', $case->owner->user, 1))->toThrow(HttpResponseException::class);
    });
});
