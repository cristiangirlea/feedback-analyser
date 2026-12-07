<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Scopes\WorkspaceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property Role $role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Workspace $workspace
 */
class Membership extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['user_id', 'role'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => Role::class,
        ];
    }

    /**
     * One person's memberships in every workspace, each with its workspace already loaded.
     * Sign-in and the list of a person's own workspaces need it before, or across, a workspace.
     * It reads a database function keyed on the person, which returns the workspace id, the
     * role and the workspace name and nothing of anyone else.
     *
     * @return Builder<self>
     */
    public static function acrossWorkspacesFor(int $userId): Builder
    {
        return self::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->fromRaw('app_memberships_of(?) as memberships', [$userId]);
    }

    /**
     * A row of that function carries the workspace name, which becomes the loaded workspace:
     * the workspaces table itself shows only the current one.
     *
     * @param  array<string, mixed>|object  $attributes
     * @param  string|null  $connection
     */
    public function newFromBuilder($attributes = [], $connection = null): static
    {
        $attributes = (array) $attributes;
        $name = $attributes['workspace_name'] ?? null;
        unset($attributes['workspace_name']);

        $membership = parent::newFromBuilder($attributes, $connection);

        if (is_string($name)) {
            $workspace = (new Workspace)->newFromBuilder(['id' => $membership->workspace_id, 'name' => $name], $connection);
            $membership->setRelation('workspace', $workspace);
        }

        return $membership;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
