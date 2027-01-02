<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\Workspace;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The first two locks of the one lock order, for every path that takes them: the row of the
 * current workspace, then its membership rows. Nothing locks a membership row, or inserts a
 * row that refers to a workspace others can reach, without holding that workspace's row.
 */
final class WorkspaceLocks
{
    /**
     * The row of the current workspace, before any other lock. The writes of one workspace take
     * turns on it, so a membership or invitation another request is still creating cannot be
     * missed: every read a decision rests on comes after this, never before.
     */
    public function workspace(): Workspace
    {
        return $this->ifPresent() ?? throw new NotFoundHttpException;
    }

    public function ifPresent(): ?Workspace
    {
        $id = app(WorkspaceContext::class)->id();

        return $id === null ? null : Workspace::query()->lockForUpdate()->find($id);
    }

    public function bearer(ApiToken $token): void
    {
        $locked = ApiToken::lockBearer($token);
        if (! $locked?->isUsable()) {
            throw new AuthenticationException;
        }

        $locked->requireWrite();
    }

    /**
     * Every owner row of the current workspace and the rows of the given people, in one query
     * by id, after the workspace row.
     *
     * @param  list<int>  $userIds
     */
    public function memberships(array $userIds): void
    {
        Membership::query()
            ->where(fn (Builder $query) => $query->where('role', Role::Owner)->orWhereIn('user_id', $userIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
