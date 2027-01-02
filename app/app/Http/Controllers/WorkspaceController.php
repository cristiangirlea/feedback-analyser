<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Present;
use App\Jobs\TrendWorkspaceJob;
use App\Models\Membership;
use App\Models\Workspace;
use App\Rules\NoSecret;
use App\Rules\PasswordBytes;
use App\Support\Audit;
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

    public function update(Request $request): JsonResponse
    {
        $data = $this->validateBody($request, [
            'name' => ['required_without_all:trend_factor,trend_minimum', 'filled', 'string', 'max:120', new NoSecret],
            'trend_factor' => ['sometimes', 'required', 'numeric', 'between:1.1,100', 'decimal:0,2'],
            'trend_minimum' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
        ]);

        $workspace = DB::transaction(function () use ($request, $data): Workspace {
            $this->lockForWrite($request);
            $workspace = $this->currentWorkspace();
            Gate::authorize('update', $workspace);

            $workspace->fill($data);
            $changed = $workspace->isDirty(['trend_factor', 'trend_minimum']);
            $workspace->save();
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
     * @return array{id: int, name: string, role: string, trend_factor: float, trend_minimum: int}
     */
    private function present(Request $request, Workspace $workspace): array
    {
        return Present::workspace($workspace, $this->user($request)->roleInCurrentWorkspace() ?? Role::Viewer) + [
            'trend_factor' => (float) $workspace->trend_factor,
            'trend_minimum' => $workspace->trend_minimum,
        ];
    }
}
