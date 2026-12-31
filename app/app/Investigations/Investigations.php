<?php

namespace App\Investigations;

use App\Enums\AgentRunStatus as Status;
use App\Enums\Role;
use App\Jobs\InvestigationJob;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MemorySubmissions;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Theme;
use App\Models\User;
use App\Services\RunTokens;
use App\Support\Audit;
use App\Support\WorkspaceLocks;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class Investigations
{
    public function __construct(private WorkspaceLocks $locks, private RunTokens $tokens) {}

    private function editor(User $person): void
    {
        $this->locks->workspace();
        $this->locks->memberships([$person->id]);
        if (! Membership::query()->where('user_id', $person->id)->first()?->role->atLeast(Role::Editor)) {
            throw new DomainException('An editor is required.');
        }
    }

    private function available(int $theme): void
    {
        $run = AgentRun::query()->where('theme_id', $theme)->whereIn('status', [Status::Queued, Status::Running])->lockForUpdate()->first();
        if ($run === null) {
            return;
        }
        if (! $run->expired()) {
            throw new DomainException('An investigation is in progress.');
        }
        // Nothing follows a run whose queue job was lost, so the next start ends it.
        $this->tokens->revokeFor($run);
        $this->move($run, Status::Failed, 'age_limit');
    }

    public function start(Theme $theme, User $person, ?Alert $alert = null): AgentRun
    {
        return DB::transaction(function () use ($theme, $person, $alert) {
            $this->editor($person);
            $current = Theme::query()->whereIn('status', Theme::OPEN)->lockForUpdate()->findOrFail($theme->id);
            if ($alert !== null) {
                Alert::query()->where('theme_id', $current->id)->sharedLock()->findOrFail($alert->id);
            }
            $this->available($current->id);
            $run = new AgentRun(['theme_id' => $current->id, 'started_by' => $person->id, 'alert_id' => $alert?->id]);
            $run->started_at = now();
            $this->move($run, Status::Queued, person: $person->id);
            dispatch(new InvestigationJob($run->workspace_id, $run->id));

            return $run;
        });
    }

    public function resume(AgentRun $run, string $decision, User $person, ?string $text = null): void
    {
        if ($decision === 'approved' && Brief::text($text)) {
            $current = DB::transaction(function () use ($person, $run) {
                $this->editor($person);
                AgentRun::query()->where('status', Status::AwaitingApproval)->findOrFail($run->id);

                return Draft::query()->where('agent_run_id', $run->id)->where('status', 'pending')->sole();
            });
            if ($text !== $current->text) {
                if (DB::transactionLevel() !== 0) {
                    throw new LogicException('Masking requires a separate transaction.');
                }
                $masked = app(Masker::class)->mask($text, [], 'fa-approval-'.Str::random(24), 'draft', new MemorySubmissions, app(MaskingClock::class)->now() + 30);
                if ($masked->kind !== MaskOutcome::MASKED || ! Brief::text($masked->maskedText)) {
                    throw new DomainException('The approved text could not be masked.');
                }
                $text = $masked->maskedText;
            }
        } elseif ($decision !== 'rejected' || $text !== null) {
            throw new DomainException('Invalid decision.');
        }

        DB::transaction(function () use ($run, $person, $decision, $text) {
            $this->editor($person);
            $current = AgentRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($current->status !== Status::AwaitingApproval) {
                throw new DomainException('This run is not waiting for approval.');
            }
            $this->available($current->theme_id);
            $draft = Draft::query()->where('agent_run_id', $current->id)->where('status', 'pending')->lockForUpdate()->sole();
            $draft->reviewer_id = $person->id;
            $draft->text = $text ?? $draft->text;
            $draft->status = $decision;
            if (! $draft->save()) {
                throw new LogicException('The decision could not be saved.');
            }
            $current->decision = $decision;
            $current->started_at = now();
            $current->continuations = 0;
            $this->tokens->revokeFor($current);
            $this->move($current, Status::Running, person: $person->id);
            dispatch(new InvestigationJob($current->workspace_id, $current->id));
        });
    }

    public function move(AgentRun $run, Status $to, ?string $reason = null, ?int $person = null): void
    {
        if (DB::transactionLevel() === 0 || ($run->exists
            ? ! $run->status->permits($to) || AgentRun::query()->lockForUpdate()->findOrFail($run->id)->status !== $run->status
            : $to !== Status::Queued)) {
            throw new LogicException('Invalid investigation transition.');
        }

        $run->status = $to;
        $run->reason = $reason;
        $run->next_check = $run->deadline = $run->analyst_job = null;
        if (! $run->save()) {
            throw new LogicException('The investigation could not be saved.');
        }
        $action = $run->decision !== null && $to === Status::Running ? 'resumed' : $to->value;
        Audit::record('investigation.'.$action, Audit::SUBJECT_AGENT_RUN, $run->id, $person);
    }
}
