<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Present;
use App\Models\Membership;
use App\Models\Workspace;
use App\Rules\NoSecret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class WorkspaceController extends Controller
{
    // The person's own workspaces, whichever one the token is bound to: switching needs them.
    public function index(Request $request): JsonResponse
    {
        $memberships = Membership::acrossWorkspacesFor($this->user($request)->id)->with('workspace');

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

    public function update(Request $request): JsonResponse
    {
        $data = $this->validateBody($request, ['name' => ['required', 'string', 'max:120', new NoSecret]]);

        $workspace = DB::transaction(function () use ($request, $data): Workspace {
            $this->lockForWrite($request);
            $workspace = $this->currentWorkspace();
            Gate::authorize('update', $workspace);

            $workspace->update(['name' => $data['name']]);

            return $workspace;
        });

        return response()->json(['data' => $this->present($request, $workspace)]);
    }

    /**
     * @return array{id: int, name: string, role: string}
     */
    private function present(Request $request, Workspace $workspace): array
    {
        return Present::workspace($workspace, $this->user($request)->roleInCurrentWorkspace() ?? Role::Viewer);
    }
}
