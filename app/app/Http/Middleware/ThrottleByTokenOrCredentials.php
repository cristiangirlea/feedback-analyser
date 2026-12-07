<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the one route that takes a token or a password: a request with a token counts against
 * the API limits, and one with a password against the very same budget as sign-in, so the
 * route gives nobody extra guesses.
 */
final class ThrottleByTokenOrCredentials
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limiter = $request->attributes->has(AuthenticateApiToken::TOKEN_ATTRIBUTE) ? 'api' : 'auth';

        return $this->throttle->handle($request, $next, $limiter);
    }
}
