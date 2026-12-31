<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Scopes\WorkspaceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $agent_run_id
 * @property string $prefix
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 */
class AgentRunToken extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['agent_run_id', 'prefix', 'token_hash', 'expires_at'];

    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public static function findBySecret(string $prefix, #[SensitiveParameter] string $hash): ?self
    {
        return self::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->fromRaw('app_run_token_by_secret(?, ?) as agent_run_tokens', [$prefix, $hash])
            ->first();
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
