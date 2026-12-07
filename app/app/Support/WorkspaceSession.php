<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DetectsLostConnections;
use PDO;
use PDOException;
use Throwable;
use WeakMap;

/**
 * The database side of the workspace context: the session setting that the row-level security
 * policies read. It is session-level, because reads run outside transactions and the context
 * changes inside them, and it is written again on every change of the context, when a
 * session opens and after every rollback, so the session never names a workspace the
 * context does not.
 *
 * It covers every session of the application's connection: the one that writes, one that only
 * reads, a direct one, and the same connection asked for under a suffixed name.
 */
final class WorkspaceSession
{
    use DetectsLostConnections;

    public const string SETTING = 'app.workspace_id';

    /** @var WeakMap<Connection, true> connections whose write failed inside a transaction that is already lost; each is settled when its own transaction ends */
    private WeakMap $stale;

    /** @var WeakMap<PDO, true> the sessions that were checked and given the setting when they opened */
    private WeakMap $begun;

    /**
     * @param  Closure(): (int|null)  $current  the workspace of the context, read at use
     */
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly string $connectionName,
        private readonly Closure $current,
    ) {
        $this->begun = new WeakMap;
        $this->stale = new WeakMap;
    }

    public function apply(?int $workspaceId): void
    {
        // Sessions that are not open yet are written by begin() when they open.
        foreach ($this->database->getConnections() as $connection) {
            if ($this->isOurs($connection)) {
                $this->write($connection, $workspaceId);
            }
        }
    }

    /**
     * Called when a connection is made or made again. A session that is not open yet opens
     * later, at the first statement, so the check waits there: a route that asks the database
     * nothing never touches it, and no statement runs on a session that was not checked.
     */
    public function opened(Connection $connection): void
    {
        if (! $this->isOurs($connection)) {
            return;
        }

        $write = $connection->getRawPdo();
        $read = $connection->getRawReadPdo();
        $direct = $connection->getRawDirectPdo();

        // Sessions that are open already, as a suffixed name opens them at once. The manager has
        // kept the connection by now, so one that fails the check is forgotten before the refusal
        // leaves: asked for again, it is opened and checked again.
        try {
            foreach ([$write, $read, $direct] as $session) {
                if ($session instanceof PDO) {
                    $this->begin($session);
                }
            }
        } catch (Throwable $e) {
            $connection->disconnect();

            foreach (array_keys($this->database->getConnections()) as $name) {
                if (ConnectionName::is($name, $this->connectionName)) {
                    $this->database->purge($name);
                }
            }

            throw $e;
        }

        if ($write instanceof Closure) {
            $connection->setPdo($this->beginning($write));
        }

        if ($read instanceof Closure) {
            $connection->setReadPdo($this->beginning($read));
        }

        if ($direct instanceof Closure) {
            $connection->setDirectPdo($this->beginning($direct));
        }
    }

    // A rollback undoes a setting written inside the transaction, so it is written again.
    public function rolledBack(Connection $connection): void
    {
        if ($this->isOurs($connection)) {
            $this->write($connection, ($this->current)());
        }
    }

    public function committed(Connection $connection): void
    {
        if (isset($this->stale[$connection]) && $this->isOurs($connection)) {
            $this->write($connection, ($this->current)());
        }
    }

    private function isOurs(mixed $connection): bool
    {
        return $connection instanceof Connection && ConnectionName::is($connection->getName(), $this->connectionName);
    }

    /**
     * @param  Closure(): PDO  $open
     * @return Closure(): PDO
     */
    private function beginning(Closure $open): Closure
    {
        return function () use ($open): PDO {
            $session = $open();
            $this->begin($session);

            return $session;
        };
    }

    /**
     * A new session starts in the workspace of the context or in none, written before anything
     * else: a default of the role, of the database or of the client must never choose it. Then
     * the role is checked; it must not be a privileged one.
     */
    private function begin(PDO $session): void
    {
        if (isset($this->begun[$session])) {
            return;
        }

        $this->set($session, ($this->current)());

        DatabaseRole::assertSafe($session);

        $this->begun[$session] = true;
    }

    private function set(PDO $session, ?int $workspaceId): void
    {
        // Empty for "none": the policies match no row then.
        $session->prepare('select set_config(?, ?, false)')->execute([self::SETTING, $workspaceId === null ? '' : (string) $workspaceId]);
    }

    private function write(Connection $connection, ?int $workspaceId): void
    {
        $sessions = [];

        foreach ([$connection->getRawPdo(), $connection->getRawReadPdo(), $connection->getRawDirectPdo()] as $session) {
            if ($session instanceof PDO) {
                $sessions[spl_object_id($session)] = $session;
            }
        }

        try {
            foreach ($sessions as $session) {
                $this->set($session, $workspaceId);
            }

            unset($this->stale[$connection]);
        } catch (PDOException $e) {
            if ($connection->transactionLevel() > 0) {
                // The transaction has failed and takes no statement; its rollback restores the setting.
                $this->stale[$connection] = true;

                return;
            }

            if (! $this->causedByLostConnection($e)) {
                throw $e;
            }

            // The next statement opens a new session, which begins in the workspace of the context.
            $connection->reconnect();
        }
    }
}
