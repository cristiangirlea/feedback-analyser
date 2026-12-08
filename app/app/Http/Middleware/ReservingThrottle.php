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
 * together cannot all pass on one remaining attempt and a refused reservation charges none of its
 * counters. Gate limits are reserved first and on their own, and keep their charge when the rest
 * refuse.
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

        // Each stage keeps the limits' own indexes, which the counts come back by.
        $stages = [];
        foreach ($gates as $i => $gate) {
            $stages[] = [$i => $gate];
        }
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
                $this->refuse($request, $shown, $counts, $reservation->counts);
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
     * Answers with the latest end among the shown counters of the refused reservation that stay
     * full, since an earlier retry would be refused again. When none of them is (only a hidden
     * limit refused), the answer gives no time at all: any time it gave would be one the hidden
     * counter may still refuse at.
     *
     * @param  array<int, object>  $shown
     * @param  array<int, RateCount>  $counts  every count so far, by limit
     * @param  array<int, RateCount>  $refused  the counts of the reservation that was refused
     */
    private function refuse(Request $request, array $shown, array $counts, array $refused): never
    {
        /** @var DatabaseRateLimiter $limiter */
        $limiter = $this->limiter;
        $visible = array_intersect_key($counts, $shown);
        $full = array_filter(array_intersect_key($refused, $shown), fn (RateCount $count): bool => $count->isFull());
        $candidates = $full === [] ? $visible : $full;

        $named = array_key_first($candidates);
        foreach ($candidates as $i => $count) {
            $later = $count->resetsAtMicroseconds > $candidates[$named]->resetsAtMicroseconds;
            $tighter = $count->remaining() < $candidates[$named]->remaining();

            if ($full === [] ? $tighter : $later) {
                $named = $i;
            }
        }

        $count = $counts[$named];
        $limit = $shown[$named];
        $headers = [
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => $count->remaining(),
        ];

        if ($full !== []) {
            $headers['Retry-After'] = $count->retryAfter($limiter->now());
            $headers['X-RateLimit-Reset'] = $count->resetsAt();
        }

        throw is_callable($limit->responseCallback)
            ? new HttpResponseException(($limit->responseCallback)($request, $headers))
            : new ThrottleRequestsException('Too Many Attempts.', null, $headers);
    }
}
