<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Scopes\WorkspaceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $email
 * @property Role $role
 * @property string $prefix
 * @property string $secret_hash
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Workspace $workspace
 */
class Invitation extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['email', 'role', 'prefix', 'secret_hash', 'expires_at'];

    protected $hidden = ['secret_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * The secret names the workspace, so this lookup runs before one is set, through a database
     * function that returns a row only for the prefix and the hash of the whole secret.
     */
    public static function findBySecret(string $prefix, #[SensitiveParameter] string $hash): ?self
    {
        return self::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->fromRaw('app_invitation_by_secret(?, ?) as invitations', [$prefix, $hash])
            ->first();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
