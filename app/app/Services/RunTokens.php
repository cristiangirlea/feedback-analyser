<?php

namespace App\Services;

use App\Exceptions\WorkspaceContextException;
use App\Models\AgentRun;
use App\Models\AgentRunToken;
use App\Support\Secret;
use App\Support\WorkspaceContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/** Issue in the process that sends the investigation job so the plain text never enters a queue payload. */
final class RunTokens
{
    public function issue(AgentRun $run): IssuedRunToken
    {
        $ttl = Config::integer('agent.token_ttl_seconds');
        if ($ttl <= 0) {
            throw new InvalidArgumentException('A run token needs a positive lifetime.');
        }
        self::checkWorkspace($run);

        $expires = now()->addSeconds($ttl);
        if ($run->deadline !== null) {
            $expires = $expires->min($run->deadline);
        }
        if ($run->started_at !== null) {
            $expires = $expires->min($run->started_at->copy()->addSeconds(Config::integer('agent.max_age_seconds')));
        }

        for ($attempt = 1; ; $attempt++) {
            $secret = Secret::generate(Secret::RUN);

            try {
                $token = DB::transaction(fn () => AgentRunToken::query()->create([
                    'agent_run_id' => $run->id,
                    'prefix' => $secret['prefix'],
                    'token_hash' => $secret['hash'],
                    'expires_at' => $expires,
                ]));

                return new IssuedRunToken($token, $secret['plainText']);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    public function revokeFor(AgentRun $run): void
    {
        self::checkWorkspace($run);
        AgentRunToken::query()->where('agent_run_id', $run->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    private static function checkWorkspace(AgentRun $run): void
    {
        if ($run->workspace_id !== app(WorkspaceContext::class)->id()) {
            throw WorkspaceContextException::mismatch('AgentRunToken');
        }
    }

    public function resolve(#[SensitiveParameter] ?string $plainText): ?AgentRunToken
    {
        $prefix = Secret::prefixOf(Secret::RUN, $plainText);
        if ($plainText === null || $prefix === null) {
            return null;
        }
        $token = AgentRunToken::findBySecret($prefix, Secret::hash($plainText));

        return Secret::matches($token?->token_hash, $plainText) && $token?->isUsable() ? $token : null;
    }
}
