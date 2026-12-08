<?php

namespace App\Http\Middleware;

use App\Support\DatabaseRateLimiter;
use App\Support\GateLimit;
use App\Support\RateBudget;
use App\Support\RateCount;
use Closure;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's throttle, bound in its place, deciding by reservation: a request takes a slot
 * of every limit of its group before the handler runs, or of none, so requests that arrive
 * together cannot all pass on one remaining attempt and a refused request uses up no budget.
 * Gate limits are reserved first and on their own; the rest together.
 */
class ReservingThrottle extends ThrottleRequests
{
    public function __construct(DatabaseRateLimiter $limiter)
    {
        parent::__construct($limiter);
    }

    // As the framework's, keeping which limits are gates.
    protected function handleRequestUsingNamedLimiter($request, Closure $next, $limiterName, Closure $limiter)
    {
        $limiterResponse = $limiter($request);

        if ($limiterResponse instanceof Response) {
            return $limiterResponse;
        } elseif ($limiterResponse instanceof Unlimited) {
            return $next($request);
        }

        return $this->handleRequest(
            $request,
            $next,
            Collection::wrap($limiterResponse)->map(fn ($limit): object => (object) [
                'key' => static::$shouldHashKeys ? md5($limiterName.$limit->key) : $limiterName.':'.$limit->key,
                'maxAttempts' => $limit->maxAttempts,
                'decaySeconds' => $limit->decaySeconds,
                'afterCallback' => $limit->afterCallback,
                'responseCallback' => $limit->responseCallback,
                'gate' => $limit instanceof GateLimit,
            ])->all()
        );
    }

    /**
     * @param  Request  $request
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int, afterCallback: ?callable, responseCallback: ?callable, gate?: bool}>  $limits
     */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        /** @var DatabaseRateLimiter $limiter */
        $limiter = $this->limiter;

        // A limit counted after the answer cannot be decided before it; refused before anything counts.
        foreach ($limits as $limit) {
            if ($limit->afterCallback !== null) {
                throw new LogicException('A rate limit that counts after the response is not supported.');
            }
        }

        $gates = array_filter($limits, fn (object $limit): bool => $limit->gate ?? false);
        $rest = array_diff_key($limits, $gates);
        $shown = $gates === [] ? $limits : $gates;
        $counts = [];

        $stages = array_map(fn (object $gate): array => [$gate], $gates);
        $stages[] = $rest;

        foreach ($stages as $stage) {
            if ($stage === []) {
                continue;
            }

            $reservation = $limiter->reserve(array_map(
                fn (object $limit): RateBudget => new RateBudget($limit->key, $limit->maxAttempts, $limit->decaySeconds),
                $stage,
            ));
            $counts += $reservation->counts;

            if (! $reservation->admitted) {
                $this->refuse($request, $shown, $counts);
            }
        }

        /** @var Response $response */
        $response = $next($request);

        // What this request left; the lowest of the shown limits wins the header.
        foreach ($shown as $i => $limit) {
            $response = $this->addHeaders($response, $limit->maxAttempts, $counts[$i]->remaining());
        }

        return $response;
    }

    /**
     * Answers with the latest end among the shown counters that stay full, since an earlier retry
     * would be refused again; when none is full (only a hidden limit refused), the latest end shown.
     *
     * @param  array<int, object>  $shown
     * @param  array<int, RateCount>  $counts
     */
    private function refuse(Request $request, array $shown, array $counts): never
    {
        $visible = array_intersect_key($counts, $shown);
        $full = array_filter($visible, fn (RateCount $count): bool => $count->isFull());
        $candidates = $full === [] ? $visible : $full;

        $named = array_key_first($candidates);
        foreach ($candidates as $i => $count) {
            if ($count->resetsAtMicroseconds > $candidates[$named]->resetsAtMicroseconds) {
                $named = $i;
            }
        }

        $count = $counts[$named];
        $limit = $shown[$named];
        $headers = [
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => $count->remaining(),
            'Retry-After' => $count->retryAfter(),
            'X-RateLimit-Reset' => $count->resetsAt(),
        ];

        throw is_callable($limit->responseCallback)
            ? new HttpResponseException(($limit->responseCallback)($request, $headers))
            : new ThrottleRequestsException('Too Many Attempts.', null, $headers);
    }
}
