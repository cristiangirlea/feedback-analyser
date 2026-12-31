<?php

namespace App\Jobs;

use App\Analyst\AnalystCalls;
use App\Bridge\BridgeCalls;
use App\Enums\AgentRunStatus as Status;
use App\Investigations\Brief;
use App\Investigations\Investigations;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Workspace;
use App\Services\RunTokens;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Job;
use Throwable;

final class InvestigationJob extends WorkspaceJob
{
    private const int TIMEOUT_MS = 300000;

    private const array PASSING = ['tools_unreachable', 'model_unreachable', 'model_busy', 'database_unreachable'];

    private const array ERRORS = [
        'model_not_configured', 'model_unavailable', 'model_refused',
        'model_failed', 'model_invalid_answer', 'database_not_configured', 'tools_not_configured',
        'tools_unauthorised', 'theme_gone', 'comment_gone', 'tool_arguments', 'tool_invalid_answer',
        'tool_failed', 'tool_busy', 'invalid_answer', 'not_paused', 'wrong_run',
    ];

    public function __construct(int $workspaceId, public readonly int $runId)
    {
        parent::__construct($workspaceId);
        $this->onConnection('database');
    }

    // Negative ids keep these session locks separate from the analyst's positive run ids.
    public function handle(AnalystCalls $calls, Investigations $runs, RunTokens $tokens): void
    {
        if (! DB::scalar('select pg_try_advisory_lock(?::bigint)', [-$this->runId])) {
            dispatch((new self($this->workspaceId, $this->runId))->delay(Config::integer('agent.retry_seconds')));

            return;
        }

        try {
            $client = $calls->client();
            $request = DB::transaction(function () use ($client, $runs, $tokens) {
                $run = $this->locked();
                if ($run === null || $run->next_check?->isFuture()) {
                    return null;
                }
                if (! $this->allowed($run, $runs, $tokens)) {
                    return null;
                }
                if ($client === null) {
                    $tokens->revokeFor($run);
                    $runs->move($run, Status::Failed, AnalystCalls::NOT_CONFIGURED);

                    return null;
                }

                if ($run->status === Status::Queued) {
                    $runs->move($run, Status::Running);
                }
                // A late look still asks: the answer may have been waiting for it.
                if ($run->analyst_job !== null) {
                    return [$run->analyst_job, []];
                }
                if ($run->deadline !== null) {
                    if ($run->deadline->isPast()) {
                        $this->retry($run, $runs, $tokens);
                    } else {
                        $this->later($run, Config::integer('agent.retry_seconds'));
                    }

                    return null;
                }

                // Persist the latest possible end before a submission whose reply may be lost.
                $run->deadline = now()->addMilliseconds(AnalystCalls::callMs(self::TIMEOUT_MS))->ceilSecond();
                if (! $run->save()) {
                    throw new \LogicException('The deadline could not be saved.');
                }
                $tokens->revokeFor($run);
                $input = ['run_id' => $run->id];
                if ($run->decision === null) {
                    $input += [
                        'theme_id' => $run->theme_id,
                        'alert_week' => $run->alert_id === null ? null : Alert::query()->findOrFail($run->alert_id)->week_start,
                        'limits' => ['steps' => Config::integer('agent.steps'), 'tool_calls' => Config::integer('agent.tool_calls_per_run'), 'tokens' => Config::integer('agent.tokens')],
                        'token' => $tokens->issue($run)->plainText,
                    ];
                } else {
                    $input['decision'] = $run->decision;
                    if ($run->decision === 'approved') {
                        $input['text'] = Draft::query()->where('agent_run_id', $run->id)->sole()->text;
                    }
                }

                return [null, $input];
            });
            if ($request === null || $client === null) {
                return;
            }
            [$id, $input] = $request;
            $answer = $this->contact($client, $id, $input);
            DB::transaction(function () use ($id, $answer, $runs, $tokens) {
                $run = $this->locked();
                if ($run === null || $run->analyst_job !== $id || ! $this->allowed($run, $runs, $tokens)) {
                    return;
                }
                if ((is_string($answer) || ! $answer->isTerminal()) && $run->deadline?->isPast()) {
                    $this->retry($run, $runs, $tokens);

                    return;
                }
                if (is_string($answer)) {
                    if ($answer === 'lost') {
                        $this->retry($run, $runs, $tokens);
                    } elseif ($answer === 'refused') {
                        $tokens->revokeFor($run);
                        $runs->move($run, Status::Failed, AnalystCalls::REFUSED);
                    } elseif ($answer === 'busy' && $id === null) {
                        $this->retry($run, $runs, $tokens, busy: true);
                    } else {
                        $this->later($run, Config::integer('agent.retry_seconds'));
                    }

                    return;
                }
                if (! $answer->isTerminal()) {
                    $run->analyst_job = $answer->id;
                    $this->later($run, Config::integer('agent.poll_seconds'));

                    return;
                }
                $this->ended($run, $answer, $runs, $tokens);
            });
        } finally {
            DB::scalar('select pg_advisory_unlock(?::bigint)', [-$this->runId]);
        }
    }

    private function locked(): ?AgentRun
    {
        if (Workspace::query()->sharedLock()->find($this->workspaceId) === null) {
            return null;
        }

        return AgentRun::query()->whereIn('status', [Status::Queued, Status::Running])->lockForUpdate()->find($this->runId);
    }

    private function allowed(AgentRun $run, Investigations $runs, RunTokens $tokens): bool
    {
        $reason = null;
        if ($run->expired()) {
            $reason = 'age_limit';
        } elseif ($run->decision === null && ! Membership::query()->where('user_id', $run->started_by)->exists()) {
            $reason = 'starter_removed';
        }
        if ($reason === null) {
            return true;
        }
        $tokens->revokeFor($run);
        $runs->move($run, Status::Failed, $reason);

        return false;
    }

    /** @param array<string, mixed> $input */
    private function contact(Client $client, ?string $id, #[\SensitiveParameter] array $input): Job|string
    {
        try {
            if ($id !== null) {
                return $client->get($id);
            }
            $task = isset($input['token']) ? 'agent.investigate' : 'agent.resume';

            return $client->submit($task, $input, self::TIMEOUT_MS, 'fa-investigate-'.Str::random(32));
        } catch (BridgeException $e) {
            return BridgeCalls::kindOf($e, submitting: $id === null);
        }
    }

    private function later(AgentRun $run, int $seconds): void
    {
        $run->next_check = now()->addSeconds($seconds)->startOfSecond();
        if (! $run->save()) {
            throw new \LogicException('The next check could not be saved.');
        }
        dispatch((new self($run->workspace_id, $run->id))->delay($seconds));
    }

    private function retry(AgentRun $run, Investigations $runs, RunTokens $tokens, bool $busy = false, string $reason = 'continuations_exhausted'): void
    {
        $tokens->revokeFor($run);
        if (! $busy && $run->continuations >= Config::integer('agent.continuations')) {
            $runs->move($run, Status::Failed, $reason);

            return;
        }
        if (! $busy) {
            $run->continuations++;
        }
        $run->analyst_job = $run->deadline = null;
        $this->later($run, Config::integer('agent.retry_seconds'));
    }

    private function ended(AgentRun $run, Job $job, Investigations $runs, RunTokens $tokens): void
    {
        $answer = $job->result ?? [];
        $outcome = $answer['outcome'] ?? null;
        if ($job->task !== ($run->decision === null ? 'agent.investigate' : 'agent.resume')) {
            $outcome = null;
        } elseif (in_array($job->status, ['cancelled', 'timed_out'], true)
            || in_array($job->error['code'] ?? null, ['deadline_exceeded', 'worker_crashed', 'service_restarted'], true)
            || in_array($outcome, ['unfinished', 'busy'], true)) {
            $passing = in_array($answer['reason'] ?? null, self::PASSING, true) ? $answer['reason'] : 'continuations_exhausted';
            $this->retry($run, $runs, $tokens, busy: $outcome === 'busy', reason: $passing);

            return;
        }

        $tokens->revokeFor($run);
        $reason = $answer['reason'] ?? null;
        if ($job->status !== 'succeeded') {
            $runs->move($run, Status::Failed, AnalystCalls::FAILED);
        } elseif ($outcome === 'failed' && count($answer) === 2 && in_array($reason, self::ERRORS, true)) {
            $runs->move($run, Status::Failed, $reason);
        } elseif ($outcome === 'stopped' && count($answer) === 2 && in_array($reason, ['steps', 'tokens', 'tool_calls'], true)) {
            $runs->move($run, Status::Stopped, $reason);
        } elseif ($run->decision === 'rejected' && $answer === ['outcome' => 'rejected']) {
            $runs->move($run, Status::Rejected);
        } elseif ($run->decision === 'approved' && $outcome === 'approved' && count($answer) === 2 && $this->approved($run, $answer['brief'] ?? null)) {
            $runs->move($run, Status::Approved);
        } elseif ($run->decision === null && $answer === ['outcome' => 'not_enough_evidence']) {
            $runs->move($run, Status::NotEnoughEvidence);
        } elseif ($run->decision === null && $outcome === 'awaiting_approval' && count($answer) === 2 && Brief::store($run, $answer['brief'] ?? null)) {
            $runs->move($run, Status::AwaitingApproval);
        } else {
            $runs->move($run, Status::Failed, 'invalid_answer');
        }
    }

    private function approved(AgentRun $run, mixed $brief): bool
    {
        $draft = Draft::query()->where('agent_run_id', $run->id)->sole();

        return $this->matches($brief, $draft->brief + ['text' => $draft->text, 'type' => $draft->type]);
    }

    // PostgreSQL may reorder object keys, but a change of value or type must fail.
    private function matches(mixed $actual, mixed $expected): bool
    {
        if (! is_array($expected)) {
            return $actual === $expected;
        }
        if (! is_array($actual) || count($actual) !== count($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || ! $this->matches($actual[$key], $value)) {
                return false;
            }
        }

        return true;
    }

    protected function whenFailed(Throwable $e): void
    {
        DB::transaction(function () {
            $run = $this->locked();
            if ($run !== null) {
                app(RunTokens::class)->revokeFor($run);
                app(Investigations::class)->move($run, Status::Failed, 'queue_failed');
            }
        });
    }
}
