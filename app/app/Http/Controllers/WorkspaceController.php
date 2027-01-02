<?php

namespace App\Http\Controllers;

use App\Comments\Retention;
use App\Enums\Role;
use App\Http\Present;
use App\Jobs\TrendWorkspaceJob;
use App\Models\Membership;
use App\Models\Workspace;
use App\Rules\NoSecret;
use App\Rules\PasswordBytes;
use App\Support\Audit;
use App\Support\RequestBody;
use App\Workspaces\WorkspaceErasure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceController extends Controller
{
    // The person's own workspaces, whichever one the token is bound to: switching needs them.
    public function index(Request $request): JsonResponse
    {
        $memberships = Membership::acrossWorkspacesFor($this->user($request)->id);

        return $this->page($request, $memberships, 'workspace_id', fn (Membership $m): array => Present::workspace($m->workspace, $m->role));
    }

    // The creator becomes the owner. The token stays in its own workspace; signing in picks the new one.
    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $this->validateBody($request, ['name' => ['required', 'string', 'max:120', new NoSecret]]);

        $workspace = DB::transaction(function () use ($request, $data, $user): Workspace {
            $this->lockForWrite($request);
            $workspace = Workspace::query()->create(['name' => $data['name']]);

            $this->context()->run($workspace->id, function () use ($user): void {
                Membership::query()->create(['user_id' => $user->id, 'role' => Role::Owner]);
            });

            return $workspace;
        });

        return response()->json(['data' => Present::workspace($workspace, Role::Owner)], 201);
    }

    public function show(Request $request): JsonResponse
    {
        $workspace = $this->currentWorkspace();
        Gate::authorize('view', $workspace);

        return response()->json(['data' => $this->present($request, $workspace)]);
    }

    public function destroy(Request $request, WorkspaceErasure $erasure, ThrottleRequests $throttle): Response
    {
        Gate::authorize('erase', $this->currentWorkspace());

        // Reserve outside the transaction so a refused confirmation still counts.
        return $throttle->handle($request, function () use ($request, $erasure): Response {
            $data = $this->validateBody($request, [
                'name' => ['required', 'string', 'max:120'],
                'password' => ['required', 'string', new PasswordBytes],
            ]);

            $erasure->erase($this->user($request), $this->token($request), $data['name'], $data['password']);

            return response()->noContent();
        }, 'auth');
    }

    public function previewRetention(Request $request): JsonResponse
    {
        Gate::authorize('update', $this->currentWorkspace());
        $data = $this->validateBody($request, [
            'months' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,2}\z/', 'integer', 'max:120'],
        ], $request->query());

        return response()->json(['data' => Retention::preview((int) $data['months'])]);
    }

    public function update(Request $request): JsonResponse
    {
        $body = RequestBody::of($request);
        // Only a JSON null can switch retention off, even after empty strings have been normalised.
        if (array_key_exists('retention_months', $body)) {
            $raw = $request->isJson() ? json_decode($request->getContent(), true) : [];
            $value = is_array($raw) && array_key_exists('retention_months', $raw) ? $raw['retention_months'] : false;
            $body['retention_months'] = is_int($value) || $value === null ? $value : false;
        }
        $data = $this->validateBody($request, [
            'retention_months' => ['sometimes', 'nullable', 'integer:strict', 'between:1,120'],
            'retention_preview' => ['sometimes', 'array:months,count,before', 'required_array_keys:months,count,before'],
            'retention_preview.months' => ['integer:strict', 'same:retention_months'],
            'retention_preview.count' => ['integer:strict', 'min:0'],
            'retention_preview.before' => ['date_format:Y-m-d'],
            'name' => [array_key_exists('retention_months', $body) ? 'sometimes' : 'required_without_all:trend_factor,trend_minimum', 'filled', 'string', 'max:120', new NoSecret],
            'trend_factor' => ['sometimes', 'required', 'numeric', 'between:1.1,100', 'decimal:0,2'],
            'trend_minimum' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
        ], $body);

        $workspace = DB::transaction(function () use ($request, $data): Workspace {
            $this->lockForWrite($request);
            $workspace = $this->currentWorkspace();
            Gate::authorize('update', $workspace);

            if (isset($data['retention_preview'])) {
                $shown = $data['retention_preview'];
                $fresh = Retention::preview($data['retention_months']);
                abort_if($shown['count'] !== $fresh['count'] || $shown['before'] !== $fresh['before'], 409);
                unset($data['retention_preview']);
            }

            $oldMonths = $workspace->retention_months;
            $workspace->fill($data);
            $changed = $workspace->isDirty(['trend_factor', 'trend_minimum']);
            $workspace->save();
            if ($oldMonths !== $workspace->retention_months) {
                Audit::record('workspace.retention_updated', 'workspace', $workspace->id, $this->user($request)->id);
            }
            if ($changed) {
                Audit::record('workspace.trend_updated', 'workspace', $workspace->id, $this->user($request)->id);
                TrendWorkspaceJob::dispatchAfterCommit($workspace->id);
            }
            $workspace->refresh();

            return $workspace;
        });

        return response()->json(['data' => $this->present($request, $workspace)]);
    }

    /**
     * @return array{id: int, name: string, role: string, trend_factor: float, trend_minimum: int, retention_months: int|null}
     */
    private function present(Request $request, Workspace $workspace): array
    {
        return Present::workspace($workspace, $this->user($request)->roleInCurrentWorkspace() ?? Role::Viewer) + [
            'trend_factor' => (float) $workspace->trend_factor,
            'trend_minimum' => $workspace->trend_minimum,
            'retention_months' => $workspace->retention_months,
        ];
    }
}
