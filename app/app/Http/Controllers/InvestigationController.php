<?php

namespace App\Http\Controllers;

use App\Enums\AgentRunStatus as Status;
use App\Investigations\Brief;
use App\Investigations\InvestigationMarkdown;
use App\Investigations\Investigations;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MemorySubmissions;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Theme;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class InvestigationController extends Controller
{
    /** @return Builder<AgentRun> */
    private static function runs(): Builder
    {
        return AgentRun::query()
            ->joinSub(Theme::query()->select('id', 'name', 'status'), 'theme', 'theme.id', '=', 'agent_runs.theme_id')
            ->leftJoinSub(Alert::query()->select('id', 'week_start'), 'alert', 'alert.id', '=', 'agent_runs.alert_id')
            ->leftJoinSub(Draft::query()->select('agent_run_id', 'reviewer_id'), 'draft', 'draft.agent_run_id', '=', 'agent_runs.id')
            ->join('users as starter', 'starter.id', '=', 'agent_runs.started_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'draft.reviewer_id')
            ->select('agent_runs.*', 'theme.name as theme_name', 'theme.status as theme_status', 'alert.week_start as alert_week',
                'starter.name as starter_name', 'draft.reviewer_id', 'reviewer.name as reviewer_name');
    }

    /** @return array<string, mixed> */
    private static function row(AgentRun $run): array
    {
        return [
            'id' => $run->id, 'status' => $run->status->value, 'reason' => $run->reason,
            'theme' => ['id' => $run->theme_id, 'name' => $run->theme_name, 'status' => $run->theme_status],
            'alert_id' => $run->alert_id, 'alert_week' => $run->alert_week,
            'started_by' => ['id' => $run->started_by, 'name' => $run->starter_name],
            'started_at' => $run->created_at?->toIso8601ZuluString(),
            'decision' => $run->decision,
            'decided_by' => $run->reviewer_id === null ? null : ['id' => $run->reviewer_id, 'name' => $run->reviewer_name],
        ];
    }

    /** @return array<string, mixed> */
    private static function detail(int $id): array
    {
        $run = self::runs()->where('agent_runs.id', $id)->firstOrFail();
        $row = self::row($run);
        $draft = Draft::query()->where('agent_run_id', $id)->first();
        if ($draft === null) {
            return $row + ['draft' => null];
        }

        $comments = Comment::query()->whereKey($draft->evidence_ids)->get(['id', 'commented_at', 'rating'])->keyBy('id');
        $brief = $draft->brief;
        $lost = true;
        foreach ($brief['evidence'] as $index => $citation) {
            $comment = $comments->get($citation['comment_id']);
            $deleted = $comment === null || $citation['quote'] === null;
            $lost = $lost && $deleted;
            $brief['evidence'][$index] = [
                'comment_id' => $citation['comment_id'], 'quote' => $deleted ? null : $citation['quote'],
                'date' => $comment?->commented_at?->toIso8601ZuluString(), 'rating' => $comment?->rating, 'deleted' => $deleted,
            ];
        }

        return $row + ['draft' => $draft->only(['revision', 'status', 'type', 'text']) + $brief + [
            'lost_evidence' => $lost, 'reviewer' => $row['decided_by'], 'reviewed_at' => $draft->reviewed_at?->toIso8601ZuluString(),
        ]];
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        return $this->snapshot(function () use ($request) {
            $query = self::runs();
            if ($request->query->has('status')) {
                $status = $request->query('status');
                if (! is_string($status) || Status::tryFrom($status) === null) {
                    Investigations::refuse('invalid_status');
                }
                $query->where('agent_runs.status', $status);
            }
            [$size, $after] = $this->pageRequest($request->query(), 'id');
            $total = (clone $query)->count();
            if ($after !== null) {
                $query->where('agent_runs.id', '<', $after);
            }
            $rows = $query->orderByDesc('agent_runs.id')->limit($size + 1)->get();
            $page = $rows->take($size);
            $last = $page->last();
            $next = $last !== null && $rows->count() > $size ? (new Cursor(['id' => $last->id], true))->encode() : null;

            return response()->json(['data' => $page->map(self::row(...)), 'meta' => [
                'per_page' => $size, 'next_cursor' => $next, 'total' => $total,
                'awaiting_approval' => AgentRun::query()->where('status', Status::AwaitingApproval)->count(),
            ]]);
        });
    }

    public function show(string $workspace, string $investigation): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        return response()->json(['data' => $this->snapshot(fn () => self::detail((int) $investigation))]);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        // The framework trims strings, which would change a quote before it was checked.
        $body = json_decode($request->getContent(), true);
        if (! $request->isJson() || ! is_array($body)) {
            Investigations::refuse('invalid_fields');
        }

        return $body;
    }

    public function start(Request $request, Investigations $runs, string $workspace, string $theme): JsonResponse
    {
        $found = Theme::query()->findOrFail((int) $theme);
        Gate::authorize('investigate', $this->currentWorkspace());
        $body = $request->getContent() === '' ? [] : self::body($request);
        if (array_diff(array_keys($body), ['alert_id']) !== []) {
            Investigations::refuse('invalid_fields');
        }
        $id = $body['alert_id'] ?? null;
        if ($id !== null && (! is_int($id) || $id < 1 || $id >= 10 ** 18)) {
            Investigations::refuse('invalid_alert');
        }
        $alert = $id === null ? null : Alert::query()->where('theme_id', $found->id)->findOrFail($id);

        return DB::transaction(function () use ($request, $runs, $found, $alert) {
            $run = $runs->start($found, $this->user($request), $alert, $this->token($request));

            return response()->json(['data' => self::detail($run->id)], 201);
        });
    }

    /** @return array{AgentRun, int, array<string, mixed>} */
    private function review(Request $request, string $id): array
    {
        $run = AgentRun::query()->findOrFail((int) $id);
        Gate::authorize('investigate', $this->currentWorkspace());
        $body = self::body($request);
        $revision = $body['revision'] ?? null;
        if (! is_int($revision) || $revision < 1) {
            Investigations::refuse('invalid_revision');
        }
        unset($body['revision']);

        return [$run, $revision, $body];
    }

    public function edit(Request $request, Investigations $runs, string $workspace, string $investigation): JsonResponse
    {
        [$run, $revision, $changes] = $this->review($request, $investigation);
        $staff = ['text', 'changed', 'cause_guess'];
        if ($changes === [] || array_diff(array_keys($changes), ['type', 'evidence', ...$staff]) !== []) {
            Investigations::refuse('invalid_fields');
        }
        $texts = array_intersect($staff, array_keys($changes));
        if ($texts !== []) {
            $draft = Investigations::reviewDraft($run, $revision);
            $stored = $draft->brief + ['text' => $draft->text];
            $deadline = app(MaskingClock::class)->now() + 30;
            foreach ($texts as $field) {
                // What is stored is masked already, so an outage of the masking cannot hold up another edit.
                if ($changes[$field] !== $stored[$field]) {
                    $changes[$field] = self::mask($field, $changes[$field], $deadline);
                }
            }
        }

        return DB::transaction(function () use ($request, $runs, $run, $revision, $changes) {
            $runs->edit($run, $revision, $this->user($request), $this->token($request), $changes);

            return response()->json(['data' => self::detail($run->id)]);
        });
    }

    private static function mask(string $field, #[\SensitiveParameter] mixed $text, float $deadline): string
    {
        if (! Brief::text($text)) {
            throw new HttpResponseException(response()->json(['code' => 'invalid_brief', 'field' => $field], 422));
        }
        try {
            $masked = app(Masker::class)->mask($text, [], 'fa-approval-'.Str::random(24), 'draft', new MemorySubmissions, $deadline);
        } catch (Throwable) {
            Investigations::refuse('masking_failed', 503);
        }
        if ($masked->kind !== MaskOutcome::MASKED) {
            Investigations::refuse('masking_failed', 503);
        }

        return $masked->maskedText;
    }

    public function decide(Request $request, Investigations $runs, string $workspace, string $investigation, string $action): JsonResponse
    {
        [$run, $revision, $changes] = $this->review($request, $investigation);
        if ($changes !== []) {
            Investigations::refuse('invalid_fields');
        }

        return DB::transaction(function () use ($request, $runs, $run, $revision, $action) {
            $runs->resume($run, $action === 'approve' ? 'approved' : 'rejected', $this->user($request), $revision, $this->token($request));

            return response()->json(['data' => self::detail($run->id)]);
        });
    }

    public function export(Request $request, string $workspace, string $investigation): Response
    {
        Gate::authorize('view', $this->currentWorkspace());
        $data = $this->snapshot(fn () => self::detail((int) $investigation));
        $format = $request->query('format', 'json');
        if (! in_array($format, ['json', 'markdown'], true)) {
            Investigations::refuse('invalid_format');
        }
        // The approved draft is the app's own record, so it stands when the run failed after the decision.
        if (! in_array($data['status'], ['approved', 'failed'], true) || ($data['draft']['status'] ?? null) !== 'approved') {
            Investigations::refuse('not_approved', 409);
        }
        $data['started_by'] = $data['started_by']['id'];
        $data['decided_by'] = $data['draft']['reviewer'] = $data['decided_by']['id'];
        $json = $format === 'json';
        if ($json) {
            foreach ($data['draft']['evidence'] as $index => $citation) {
                if ($citation['deleted']) {
                    $data['draft']['evidence'][$index]['note'] = 'source deleted';
                }
            }
        }
        $name = 'investigation-'.$data['id'].($json ? '.json' : '.md');
        $headers = [
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store, no-cache, max-age=0',
        ];

        return $json ? response()->json($data, 200, $headers)
            : response(InvestigationMarkdown::render($data), 200, $headers + ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }
}
