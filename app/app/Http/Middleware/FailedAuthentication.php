<?php

namespace App\Http\Middleware;

use App\Support\DatabaseRateLimiter;
use App\Support\RateBudget;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

final readonly class FailedAuthentication
{
    public function __construct(private DatabaseRateLimiter $limiter) {}

    // Failures are counted per address before the answer is chosen; past the budget it is 429 until it frees up.
    public function refuse(Request $request): never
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
}
