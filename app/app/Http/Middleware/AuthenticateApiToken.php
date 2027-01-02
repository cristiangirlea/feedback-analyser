<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\User;
use App\Services\ApiTokens;
use App\Support\Secret;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Auth\RequestGuard;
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
        private readonly FailedAuthentication $failures,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('api');
        assert($guard instanceof RequestGuard);

        // Nothing from an earlier request in the same process may carry over.
        $this->context->clear();
        $guard->forgetUser();

        $credentials = $request->routeIs('auth.login', 'auth.register');
        $bearer = $request->bearerToken();
        if ($credentials && Secret::prefixOf(Secret::RUN, $bearer) !== null) {
            $this->failures->refuse($request);
        }

        $token = $this->tokens->resolve($bearer);

        // A read-only bearer still has to pass the API limit and write check on a password route.
        if (($credentials && $token?->can_write !== false) || ($request->routeIs('invitations.accept') && $bearer === null)) {
            return $next($request);
        }

        if ($token === null) {
            $this->failures->refuse($request);
        }

        $this->context->set($token->workspace_id);

        try {
            $user = $this->memberBehind($token);

            if ($user === null) {
                $this->failures->refuse($request);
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
