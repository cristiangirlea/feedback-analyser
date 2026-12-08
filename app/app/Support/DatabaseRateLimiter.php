<?php

namespace App\Support;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The framework's limiter, counted in the `rate_limits` table on the write connection. A request
 * reserves one slot of each of its limits in one short transaction: the counters are locked in a
 * fixed order, the database clock is read once, and the request is added to every counter only
 * if every one has room; otherwise nothing is written. A window starts with its first admitted
 * request and lasts its decay; the first request after it ends starts the next one.
 *
 * Keys are stored as an HMAC-SHA-256 under a secret, not in clear: a plain hash of an address
 * or an email could be found again by hashing every candidate.
 */
class DatabaseRateLimiter extends RateLimiter
{
    private const MICROSECONDS = 1_000_000;

    // Enough for a row the sweep deletes between the steps; a loop past it would hide a fault.
    private const LOCK_TRIES = 3;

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
     * Takes one slot (or `$amount`) of every budget, or of none. The counts come back by the
     * budgets' own indexes: after the charge when admitted, as they stand when refused.
     *
     * @param  array<array-key, RateBudget>  $budgets  each on a key of its own
     */
    public function reserve(array $budgets, int $amount = 1): Reservation
    {
        $ids = array_map(fn (RateBudget $budget): string => $this->id($budget->key), $budgets);

        if (count(array_unique($ids)) !== count($ids)) {
            throw new LogicException('Two limits of one reservation share a key.');
        }

        // One order of locks for every reservation, so two of them never wait on each other in a circle.
        asort($ids);
        $db = $this->db();
        $db->beginTransaction();

        try {
            $rows = [];

            // Each counter is locked, not rewritten: a refusal leaves no row version behind.
            foreach ($ids as $i => $id) {
                $rows[$i] = $this->lockCounter($db, $id);
            }

            // Read once, after every lock is held: a wait for a lock never ages the decision.
            $now = $this->now();

            $counts = [];
            $admitted = true;

            foreach ($budgets as $i => $budget) {
                $ended = (int) $rows[$i]->resets_at <= $now;
                $hits = $ended ? 0 : (int) $rows[$i]->hits;
                $end = $ended ? $now + $budget->decaySeconds * self::MICROSECONDS : (int) $rows[$i]->resets_at;
                $counts[$i] = new RateCount($hits, $budget->maxAttempts, $end);
                $admitted = $admitted && $hits + $amount <= $budget->maxAttempts;
            }

            if (! $admitted) {
                $db->rollBack();

                // As they stand: an ended window holds nothing until a request is admitted to it.
                return new Reservation(false, array_map(
                    fn (RateCount $count): RateCount => $count->hits === 0 ? new RateCount(0, $count->maxAttempts, $now) : $count,
                    $counts,
                ));
            }

            foreach ($ids as $i => $id) {
                $counts[$i] = new RateCount($counts[$i]->hits + $amount, $counts[$i]->maxAttempts, $counts[$i]->resetsAtMicroseconds);
                $db->update(
                    "update rate_limits set hits = ?, resets_at = timestamptz 'epoch' + ? * interval '1 microsecond' where key = ?",
                    [$counts[$i]->hits, $counts[$i]->resetsAtMicroseconds, $id],
                );
            }

            $db->commit();
        } catch (Throwable $e) {
            // Nothing of a reservation stays charged when part of it fails.
            $db->rollBack();

            throw $e;
        }

        return new Reservation(true, $counts);
    }

    // A missing key gets a window that has already ended; a refusal rolls the new row back with the rest.
    private function lockCounter(Connection $db, string $id): object
    {
        $select = 'select hits, (extract(epoch from resets_at) * 1000000)::bigint as resets_at from rate_limits where key = ? for update';

        for ($try = 0; $try < self::LOCK_TRIES; $try++) {
            $row = $db->selectOne($select, [$id], false) ?? $db->selectOne(<<<'SQL'
                insert into rate_limits (key, hits, resets_at) values (?, 0, 'epoch')
                on conflict (key) do nothing
                returning hits, (extract(epoch from resets_at) * 1000000)::bigint as resets_at
                SQL, [$id], false);

            // Another transaction inserted it first: its row is waited for and locked like any other.
            $row ??= $db->selectOne($select, [$id], false);

            // Still none: the sweep deleted the winner's ended row in between, so the key is tried again.
            if ($row !== null) {
                return $row;
            }
        }

        throw new RuntimeException('A rate-limit counter could not be locked: its row kept disappearing.');
    }

    // The write connection's clock in microseconds, which every window is timed by.
    public function now(): int
    {
        return (int) $this->db()->selectOne('select (extract(epoch from clock_timestamp()) * 1000000)::bigint as now', [], false)->now;
    }

    /**
     * Adds to the key's count with no limit and returns the count with the end of its window.
     */
    public function count(string $key, DateTimeInterface|DateInterval|int $decaySeconds = 60, int $amount = 1): RateCount
    {
        return $this->reserve([new RateBudget($key, PHP_INT_MAX, $this->seconds($decaySeconds))], $amount)->counts[0];
    }

    public function hit($key, $decaySeconds = 60)
    {
        return $this->count($key, $decaySeconds)->hits;
    }

    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        return $this->count($key, $decaySeconds, $amount)->hits;
    }

    // Like the middleware: a refused attempt is not counted.
    public function attempt($key, $maxAttempts, Closure $callback, $decaySeconds = 60)
    {
        if (! $this->reserve([new RateBudget($key, $maxAttempts, $this->seconds($decaySeconds))])->admitted) {
            return false;
        }

        return $callback() ?? true;
    }

    // A read for callers that only look; a decision to let a request through goes through reserve().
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
        return (int) ($this->current($key)->seconds_left ?? 0);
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

    // On the schedule. A row a reservation holds is left for the next sweep, so the sweep never waits on one.
    public function prune(): int
    {
        return $this->db()->delete(<<<'SQL'
            delete from rate_limits where key in (
                select key from rate_limits where resets_at <= clock_timestamp() for update skip locked
            )
            SQL);
    }

    // Whether the table is there, the connection's role holds every right a count needs (one list would ask for any of them), and its session may write.
    public function ready(): bool
    {
        return (bool) $this->db()->selectOne(
            "select coalesce(bool_and(has_table_privilege(current_user, to_regclass('rate_limits'), privilege)), false) and current_setting('transaction_read_only') = 'off' as writable from unnest(array['select', 'insert', 'update', 'delete']) as privilege",
            [],
            false,
        )->writable;
    }

    private function current(string $key): ?object
    {
        return $this->db()->selectOne(<<<'SQL'
            select hits, ceil(extract(epoch from resets_at - clock_timestamp()))::bigint as seconds_left
            from rate_limits where key = ? and resets_at > clock_timestamp()
            SQL, [$this->id($key)], false);
    }

    private function seconds(mixed $decay): int
    {
        return match (true) {
            is_int($decay) => $decay,
            $decay instanceof DateInterval => (new DateTimeImmutable('@0'))->add($decay)->getTimestamp(),
            // A moment is read from this server's clock; windows are timed by the database's.
            default => throw new InvalidArgumentException('A rate-limit decay is a number of seconds or an interval.'),
        };
    }

    private function id(string $key): string
    {
        return hash_hmac('sha256', $key, ($this->secret)());
    }

    private function db(): Connection
    {
        return $this->database->connection($this->connection);
    }
}
