<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ApiToken;
use App\Models\User;

final class ApiTokenPolicy
{
    // Whether the list holds every token of the workspace or only the person's own.
    public function viewAll(User $user): bool
    {
        return $user->hasRole(Role::Owner);
    }

    // Token management is an owner's; the tokens of other roles come from signing in.
    public function create(User $user): bool
    {
        return $user->hasRole(Role::Owner);
    }

    public function revoke(User $user, ApiToken $token): bool
    {
        return $token->user_id === $user->id
            ? $user->hasRole(Role::Viewer)
            : $user->hasRole(Role::Owner);
    }
}
