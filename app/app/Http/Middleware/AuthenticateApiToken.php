<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\User;
use App\Services\ApiTokens;
use App\Support\DatabaseRateLimiter;
use App\Support\RateBudget;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\RequestGuard;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the bearer token, sets the workspace it is bound to and signs its
 * user in for this request. The user must still be a member of that workspace.
 */
final class AuthenticateApiToken
{
    public const string TOKEN_ATTRIBUTE = 'api_token';

    public function __construct(
        private readonly ApiTokens $tokens,
        private readonly WorkspaceContext $context,
        private readonly DatabaseRateLimiter $limiter,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $mode = 'required'): Response
    {
        $guard = Auth::guard('api');
        assert($guard instanceof RequestGuard);

        // Nothing from an earlier request in the same process may carry over.
        $this->context->clear();
        $guard->forgetUser();

        // One route takes a password instead of a token; a token that is sent is still checked in full.
        if ($mode === 'optional' && $request->bearerToken() === null) {
            return $next($request);
        }

        // Resolved first: a valid token is never counted or blocked by what others at its address do.
        $token = $this->tokens->resolve($request->bearerToken());

        if ($token === null) {
            $this->refuse($request);
        }

        $this->context->set($token->workspace_id);

        try {
            $user = $this->memberBehind($token);

            if ($user === null) {
                $this->refuse($request);
            }

            $this->touch($token);
            $guard->setUser($user);
            $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);

            return $next($request);
        } finally {
            $this->context->clear();
            $guard->forgetUser();
        }
    }

    // Failures are counted per address before the answer is chosen; past the budget it is 429 until it frees up.
    private function refuse(Request $request): never
    {
        $failures = new RateBudget('failed-auth:'.$request->ip(), Config::integer('limits.api.failed_auth_per_address'), 60);
        $reservation = $this->limiter->reserve([$failures]);

        if (! $reservation->admitted) {
            $count = $reservation->counts[0];

            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => $count->retryAfter($this->limiter->now()),
                'X-RateLimit-Reset' => $count->resetsAt(),
            ]);
        }

        throw new AuthenticationException;
    }

    // Read through the scope: a user without a membership here has a dead token.
    private function memberBehind(ApiToken $token): ?User
    {
        if (! Membership::query()->where('user_id', $token->user_id)->exists()) {
            return null;
        }

        return User::query()->find($token->user_id);
    }

    private function touch(ApiToken $token): void
    {
        $resolution = Config::integer('tokens.last_used_resolution_seconds');

        if ($token->last_used_at !== null && $token->last_used_at->diffInSeconds(now()) < $resolution) {
            return;
        }

        $token->timestamps = false;
        $token->forceFill(['last_used_at' => now()])->save();
        $token->timestamps = true;
    }
}
