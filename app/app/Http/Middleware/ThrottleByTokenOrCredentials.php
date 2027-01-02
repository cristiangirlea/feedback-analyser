<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

// A bearer uses the API budget. Passwords share one budget across all entry points.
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
