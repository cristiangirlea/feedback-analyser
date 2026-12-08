<?php

namespace App\Http\Middleware;

use App\Support\DatabaseRateLimiter;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's throttle, bound in its place, with the order turned round: every limit of the
 * request is counted first, and the request is refused when any count is over its limit. So
 * requests that arrive together cannot all pass on one remaining attempt. A refused request
 * counts against every limit of this middleware, so a count is never lower than what was sent.
 */
class CountFirstThrottle extends ThrottleRequests
{
    public function __construct(DatabaseRateLimiter $limiter)
    {
        parent::__construct($limiter);
    }

    /**
     * @param  Request  $request
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int, afterCallback: ?callable, responseCallback: ?callable}>  $limits
     */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        /** @var DatabaseRateLimiter $limiter */
        $limiter = $this->limiter;
        $counts = [];

        // A limit counted after the answer cannot be decided before it, so it could not be exact; refused before anything counts.
        foreach ($limits as $limit) {
            if ($limit->afterCallback !== null) {
                throw new LogicException('A rate limit that counts after the response is not supported.');
            }
        }

        foreach ($limits as $i => $limit) {
            $counts[$i] = $limiter->count($limit->key, $limit->decaySeconds);
        }

        // Of the limits that refuse, the one that frees up last answers: an earlier retry would be refused again.
        $refusing = null;

        foreach ($limits as $i => $limit) {
            if ($counts[$i]->isOver($limit->maxAttempts) && ($refusing === null || $counts[$i]->retryAfter() > $counts[$refusing]->retryAfter())) {
                $refusing = $i;
            }
        }

        if ($refusing !== null) {
            $limit = $limits[$refusing];
            $headers = $this->getHeaders($limit->maxAttempts, 0, $counts[$refusing]->retryAfter());

            throw is_callable($limit->responseCallback)
                ? new HttpResponseException(($limit->responseCallback)($request, $headers))
                : new ThrottleRequestsException('Too Many Attempts.', null, $headers);
        }

        /** @var Response $response */
        $response = $next($request);

        // What this request's own count left; the lowest of the limits wins the header.
        foreach ($limits as $i => $limit) {
            $response = $this->addHeaders($response, $limit->maxAttempts, $counts[$i]->remaining($limit->maxAttempts));
        }

        return $response;
    }
}
