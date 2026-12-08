<?php

namespace App\Support;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * The framework's limiter, counted in the `rate_limits` table. A count is one statement that
 * adds the hit and returns the new total, so a caller decides from its own count and two
 * requests can never both take the last attempt. A window starts with its first hit and lasts
 * its decay; the first hit after it ends starts the next one at 1.
 *
 * Keys are stored as an HMAC-SHA-256 under a secret, not in clear: a plain hash of an address
 * or an email could be found again by hashing every candidate.
 */
class DatabaseRateLimiter extends RateLimiter
{
    /**
     * @param  Closure(): string  $secret  read at use, so the application boots without one (a build does)
     */
    public function __construct(
        Cache $cache,
        private readonly DatabaseManager $database,
        private readonly Closure $secret,
        private readonly ?string $connection = null,
    ) {
        parent::__construct($cache);
    }

    /**
     * Adds to the key's count and returns the count with the end of its window, in one step.
     */
    public function count(string $key, \DateTimeInterface|\DateInterval|int $decaySeconds = 60, int $amount = 1): RateCount
    {
        $now = $this->currentTime();

        // The old row is read under its lock; a window that has ended starts again from this hit.
        $row = $this->db()->selectOne(<<<'SQL'
            insert into rate_limits as counter (key, hits, resets_at)
            values (?, ?, ?)
            on conflict (key) do update set
                hits = case when counter.resets_at <= ? then excluded.hits else counter.hits + excluded.hits end,
                resets_at = case when counter.resets_at <= ? then excluded.resets_at else counter.resets_at end
            returning hits, resets_at
            SQL, [$this->id($key), $amount, $this->availableAt($decaySeconds), $now, $now]);

        return new RateCount((int) $row->hits, (int) $row->resets_at, $now);
    }

    public function hit($key, $decaySeconds = 60)
    {
        return $this->count($key, $decaySeconds)->hits;
    }

    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        return $this->count($key, $decaySeconds, $amount)->hits;
    }

    // Counts first, like the middleware: a refused attempt counts.
    public function attempt($key, $maxAttempts, Closure $callback, $decaySeconds = 60)
    {
        if ($this->hit($key, $decaySeconds) > $maxAttempts) {
            return false;
        }

        return $callback() ?? true;
    }

    // A read for callers that only look; a decision to let a request through goes through count().
    public function tooManyAttempts($key, $maxAttempts)
    {
        return $this->attempts($key) >= $maxAttempts;
    }

    public function attempts($key)
    {
        return (int) ($this->current($key)->hits ?? 0);
    }

    public function remaining($key, $maxAttempts)
    {
        return max(0, $maxAttempts - $this->attempts($key));
    }

    public function availableIn($key)
    {
        $row = $this->current($key);

        return $row === null ? 0 : max(0, (int) $row->resets_at - $this->currentTime());
    }

    // The count goes back to 0 and the window keeps its end, as the framework's does.
    public function resetAttempts($key)
    {
        $this->db()->update('update rate_limits set hits = 0 where key = ?', [$this->id($key)]);

        return true;
    }

    public function clear($key)
    {
        $this->db()->delete('delete from rate_limits where key = ?', [$this->id($key)]);
    }

    // On the schedule. An ended window holds nothing a count needs: the next hit would start it again.
    public function prune(): int
    {
        return $this->db()->delete('delete from rate_limits where resets_at <= ?', [$this->currentTime()]);
    }

    private function current(string $key): ?object
    {
        return $this->db()->selectOne('select hits, resets_at from rate_limits where key = ? and resets_at > ?', [$this->id($key), $this->currentTime()]);
    }

    private function id(string $key): string
    {
        return hash_hmac('sha256', $key, ($this->secret)());
    }

    private function db(): ConnectionInterface
    {
        return $this->database->connection($this->connection);
    }
}
