<?php

namespace App\Investigations;

use App\Enums\AgentRunStatus as Status;
use App\Enums\Role;
use App\Jobs\InvestigationJob;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\Alert;
use App\Models\ApiToken;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Theme;
use App\Models\User;
use App\Services\RunTokens;
use App\Support\Audit;
use App\Support\WorkspaceLocks;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class Investigations
{
    public function __construct(private WorkspaceLocks $locks, private RunTokens $tokens) {}

    /**
     * @param  Builder<Comment>  $comments
     * @param  list<int>  $sources
     * @param  list<int>|null  $ids
     * @param  Builder<Theme>  $themes
     */
    public function forgetComments(Builder $comments, array $sources, ?array $ids, Builder $themes, ?int $person): void
    {
        $records = AgentRunSource::query()->select('agent_run_id');
        $reads = (clone $records)->whereIn('source_id', $sources);
        $drafts = Draft::query();
        if ($ids === null) {
            $ownTheme = fn ($query) => $query->whereIn('theme_id', $themes);
            $drafts->whereExists((clone $comments)->whereRaw(
                'comments.id = any(array(select jsonb_array_elements_text(drafts.evidence_ids)::bigint))'
            ));
        } else {
            $batch = '{'.implode(',', $ids).'}';
            $touched = $themes->pluck('id')->all();
            $reads->where(fn ($query) => $query->whereNull('comment_ids')
                ->orWhereRaw('exists (select 1 from jsonb_array_elements_text(comment_ids) item where item::bigint = any(?::bigint[]))', [$batch]))
                ->orWhereRaw('exists (select 1 from jsonb_array_elements_text(theme_ids) item where item::bigint = any(?::bigint[]))', ['{'.implode(',', $touched).'}']);
            // Older tools could read the investigation's theme without recording any of its sources.
            $ownTheme = fn ($query) => $query->whereIntegerInRaw('theme_id', $touched)->where(fn ($query) => $query
                ->whereIn('id', (clone $records)->whereNull('comment_ids'))
                ->orWhere(fn ($query) => $query->where('status', '!=', Status::Queued)
                    ->where(fn ($query) => $query->where('tracks_theme_reads', false)->orWhereNotIn('id', $records))));
            $drafts->whereRaw('exists (select 1 from jsonb_array_elements_text(evidence_ids) item where item::bigint = any(?::bigint[]))', [$batch]);
        }
        $live = AgentRun::query()->whereIn('status', [Status::Queued, Status::Running, Status::AwaitingApproval])
            ->where(fn ($query) => $query->whereIn('id', $reads)
                ->orWhere($ownTheme)
                ->orWhereIn('id', (clone $drafts)->select('agent_run_id')));

        foreach ($live->lockForUpdate()->lazyById() as $run) {
            $this->tokens->revokeFor($run);
            $this->move($run, Status::Cancelled, person: $person);
            Draft::query()->where('agent_run_id', $run->id)->where('status', 'pending')->update(['status' => 'cancelled']);
        }

        foreach ($drafts->lockForUpdate()->lazyById() as $draft) {
            $removed = (clone $comments)->whereKey($draft->evidence_ids)->pluck('id');
            $brief = $draft->brief;
            foreach ($brief['evidence'] as $index => $row) {
                if ($removed->containsStrict($row['comment_id'])) {
                    $brief['evidence'][$index]['quote'] = null;
                    if ($ids !== null) {
                        $brief['evidence'][$index]['comment_deleted'] = true;
                    }
                }
            }
            $draft->brief = $brief;
            if (! $draft->save()) {
                throw new LogicException('The quotes could not be removed.');
            }
        }
    }

    private function editor(User $person, ?ApiToken $token): void
    {
        $this->locks->workspace();
        $this->locks->memberships([$person->id]);
        if ($token !== null) {
            $this->locks->bearer($token);
        }
        if (! Membership::query()->where('user_id', $person->id)->first()?->role->atLeast(Role::Editor)) {
            throw new AuthorizationException;
        }
    }

    private function available(int $theme): void
    {
        $run = AgentRun::query()->where('theme_id', $theme)->whereIn('status', [Status::Queued, Status::Running])->lockForUpdate()->first();
        if ($run === null) {
            return;
        }
        if (! $run->expired()) {
            self::refuse('investigation_in_progress', 409);
        }
        // Nothing follows a run whose queue job was lost, so the next start ends it.
        $this->tokens->revokeFor($run);
        $this->move($run, Status::Failed, 'age_limit');
    }

    public function start(Theme $theme, User $person, ?Alert $alert = null, ?ApiToken $token = null): AgentRun
    {
        return DB::transaction(function () use ($theme, $person, $alert, $token) {
            $this->editor($person, $token);
            $current = Theme::query()->lockForUpdate()->findOrFail($theme->id);
            if (! in_array($current->status, Theme::OPEN, true)) {
                self::refuse('theme_closed', 409);
            }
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

    public static function refuse(string $code, int $status = 422): never
    {
        throw new HttpResponseException(response()->json(['code' => $code], $status));
    }

    /** @return array{AgentRun, Draft} */
    private function pending(AgentRun $run, int $revision): array
    {
        $current = AgentRun::query()->lockForUpdate()->findOrFail($run->id);

        return [$current, self::reviewDraft($current, $revision, lock: true)];
    }

    public static function reviewDraft(AgentRun $run, int $revision, bool $lock = false): Draft
    {
        if ($run->status !== Status::AwaitingApproval) {
            self::refuse('not_awaiting_approval', 409);
        }
        $query = Draft::query()->where('agent_run_id', $run->id)->where('status', 'pending');
        $draft = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($draft === null) {
            self::refuse('not_awaiting_approval', 409);
        }
        if ($draft->revision !== $revision) {
            throw new HttpResponseException(response()->json(['code' => 'stale_revision', 'revision' => $draft->revision], 409));
        }

        return $draft;
    }

    /** @param array<string, mixed> $changes */
    private function checked(AgentRun $run, Draft $draft, array $changes): void
    {
        $brief = $changes + $draft->brief + $draft->only(['type', 'text']);
        $problem = Brief::problem($run, $brief, $draft->evidence_ids);
        if ($problem !== null) {
            throw new HttpResponseException(response()->json($problem, 422));
        }
        if ($changes !== []) {
            $draft->fill(Brief::fields($brief));
        }
    }

    /** @param array<string, mixed> $changes */
    public function edit(AgentRun $run, int $revision, User $person, ApiToken $token, array $changes): void
    {
        DB::transaction(function () use ($run, $revision, $person, $token, $changes) {
            $this->editor($person, $token);
            [$current, $draft] = $this->pending($run, $revision);
            $this->checked($current, $draft, $changes);
            $draft->revision++;
            if (! $draft->save()) {
                throw new LogicException('The draft could not be saved.');
            }
            Audit::record('investigation.edited', Audit::SUBJECT_AGENT_RUN, $current->id, $person->id);
        });
    }

    public function resume(AgentRun $run, string $decision, User $person, int $revision, ?ApiToken $token = null): void
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new DomainException('Invalid decision.');
        }

        DB::transaction(function () use ($run, $person, $decision, $revision, $token) {
            $this->editor($person, $token);
            [$current, $draft] = $this->pending($run, $revision);
            $this->available($current->theme_id);
            if ($decision === 'approved') {
                $this->checked($current, $draft, []);
            }
            $draft->reviewer_id = $person->id;
            $draft->reviewed_at = now();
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

        if ($to === Status::Running && $run->status === Status::Queued) {
            $run->tracks_theme_reads = true;
        }
        $run->status = $to;
        $run->reason = $reason;
        $run->next_check = $run->deadline = $run->analyst_job = null;
        if (! $run->save()) {
            throw new LogicException('The investigation could not be saved.');
        }
        $action = $run->decision !== null && $to === Status::Running ? ($run->decision === 'approved' ? 'approve' : 'reject') : $to->value;
        Audit::record('investigation.'.$action, Audit::SUBJECT_AGENT_RUN, $run->id, $person);
    }
}
