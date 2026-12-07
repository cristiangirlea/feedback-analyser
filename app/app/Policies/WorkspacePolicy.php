<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

/** Every answer is about the current workspace; any other one is refused. */
final class WorkspacePolicy
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function view(User $user, Workspace $workspace): bool
    {
        return $this->isCurrent($workspace) && $user->hasRole(Role::Viewer);
    }

    public function update(User $user, Workspace $workspace): bool
    {
        return $this->isCurrent($workspace) && $user->hasRole(Role::Owner);
    }

    public function manageMembers(User $user, Workspace $workspace): bool
    {
        return $this->isCurrent($workspace) && $user->hasRole(Role::Owner);
    }

    private function isCurrent(Workspace $workspace): bool
    {
        return $workspace->id === $this->context->id();
    }
}
