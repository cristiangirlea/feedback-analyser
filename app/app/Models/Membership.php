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
     * One person's memberships in every workspace. Sign-in and the list of a
     * person's own workspaces need it before, or across, a workspace; it is
     * keyed on the person, so it can never return someone else's rows.
     *
     * @return Builder<self>
     */
    public static function acrossWorkspacesFor(int $userId): Builder
    {
        return self::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $userId);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
