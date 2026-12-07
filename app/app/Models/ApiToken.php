<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Scopes\WorkspaceScope;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $name
 * @property string $prefix
 * @property string $token_hash
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ApiToken extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['user_id', 'name', 'prefix', 'token_hash', 'expires_at'];

    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * The token itself names the workspace, so this lookup runs before one is set, through a
     * database function that returns a row only for the prefix and the hash of the whole token.
     */
    public static function findBySecret(string $prefix, #[SensitiveParameter] string $hash): ?self
    {
        return self::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->fromRaw('app_token_by_secret(?, ?) as api_tokens', [$prefix, $hash])
            ->first();
    }

    /**
     * The bearer token of the current request, re-read under a row lock. A request can act in
     * another workspace than its token's (accepting an invitation), so the read runs in the
     * token's own workspace; the token comes from the authenticated request, never from input.
     */
    public static function lockBearer(self $bearer): ?self
    {
        return app(WorkspaceContext::class)->run(
            $bearer->workspace_id,
            fn (): ?self => self::query()->lockForUpdate()->find($bearer->id),
        );
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
