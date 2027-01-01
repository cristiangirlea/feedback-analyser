<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Exceptions\SearchFailed;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/** @internal */
trait RunsStatements
{
    // What the statements left of the budget, in milliseconds; none left fails the search.
    private function remaining(int $spentNanoseconds): int
    {
        $remaining = $this->settings->timeoutMilliseconds - intdiv($spentNanoseconds, 1_000_000);
        if ($remaining < 1) {
            throw new SearchFailed(SearchFailed::TIMED_OUT);
        }

        return $remaining;
    }

    /**
     * Inside a caller's transaction: a savepoint of the package's own, gone again on every path,
     * and the framework's transaction level left as it was.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function underSavepoint(ConnectionInterface $connection, #[\SensitiveParameter] Closure $work): mixed
    {
        // Random, so it can never be a savepoint of the caller or of the framework.
        $savepoint = 'retrieval_'.bin2hex(random_bytes(8));
        $connection->statement("SAVEPOINT {$savepoint}");

        try {
            $result = $work();
            $connection->statement("RELEASE SAVEPOINT {$savepoint}");

            return $result;
        } catch (Throwable $e) {
            try {
                $connection->statement("ROLLBACK TO SAVEPOINT {$savepoint}");
                $connection->statement("RELEASE SAVEPOINT {$savepoint}");
            } catch (QueryException|PDOException) {
                // The first failure is the one to report; the caller's rollback clears the rest.
            }

            throw $e;
        }
    }

    /**
     * Outside a caller's transaction: one transaction, and no open one left behind whatever is
     * thrown, also by a host's listener on the begin or the commit.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inTransaction(ConnectionInterface $connection, #[\SensitiveParameter] Closure $work): mixed
    {
        $committed = false;
        try {
            $connection->beginTransaction();
            $result = $work();
            $connection->commit();
            $committed = true;

            return $result;
        } finally {
            if (! $committed) {
                $this->abandon($connection);
            }
        }
    }

    // Only our transaction is open here, and a rollback listener must not hide the first failure.
    private function abandon(ConnectionInterface $connection): void
    {
        try {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        } catch (Throwable) {
            // Checked again below through the driver.
        }

        if ($connection instanceof Connection) {
            try {
                $pdo = $connection->getPdo();
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                // Nothing more can be done on a connection that refuses its own rollback.
            }
        }
    }

    /**
     * Sets the local statement timeout. Every statement of a search goes to the write connection,
     * where its transaction and its time limit are; a read connection would see neither.
     *
     * @return string|null the timeout that was in force, when asked for it
     */
    private function timeout(ConnectionInterface $connection, int $milliseconds, bool $returnPrevious): ?string
    {
        $previous = null;
        if ($returnPrevious) {
            // A single value, read the same way under any fetch mode; no guess stands in for it.
            $previous = $connection->scalar("SELECT current_setting('statement_timeout')", [], false);
            if (! is_string($previous) || $previous === '') {
                throw new SearchFailed(null);
            }
        }
        $connection->select("SELECT set_config('statement_timeout', CAST(? AS text), true)", [$milliseconds.'ms'], false);

        return $previous;
    }

    private function restoreTimeout(ConnectionInterface $connection, ?string $outerTimeout): void
    {
        // A local setting outlives a savepoint, so a caller gets its own value back.
        if ($outerTimeout !== null) {
            $connection->select("SELECT set_config('statement_timeout', CAST(? AS text), true)", [$outerTimeout], false);
        }
    }

    // Random, version 4: an id tells a caller nothing about searches in other scopes.
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
