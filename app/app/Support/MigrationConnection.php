<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Keeps the connection of the role that owns the tables to the migrate commands. A request, a
 * job or any other command that asks for it, under its own name or with a suffix, is refused,
 * and it is forgotten when the migration ends, so nothing that runs later in the same process
 * finds it open.
 */
final class MigrationConnection
{
    public const string NAME = 'migration';

    private int $migrating = 0;

    public function __construct(private readonly DatabaseManager $database) {}

    public static function isMigrateCommand(?string $command): bool
    {
        return $command !== null && preg_match('/\Amigrate(:[a-z-]+)?\z/', $command) === 1;
    }

    public function commandStarting(?string $command): void
    {
        if (self::isMigrateCommand($command)) {
            $this->migrating++;
        }
    }

    public function commandFinished(?string $command): void
    {
        if (self::isMigrateCommand($command) && --$this->migrating <= 0) {
            $this->migrating = 0;
            $this->forget();
        }
    }

    public function opened(Connection $connection): void
    {
        if (! ConnectionName::is($connection->getName(), self::NAME) || $this->migrating > 0) {
            return;
        }

        // Not kept under any name: the next attempt is refused the same way.
        $connection->disconnect();
        $this->forget();

        throw new RuntimeException('The database connection ['.self::NAME.'] belongs to the role that owns the tables and is for `php artisan migrate --database='.self::NAME.'` only.');
    }

    // The manager keeps a connection under the name it was asked for, suffix included.
    private function forget(): void
    {
        foreach (array_keys($this->database->getConnections()) as $name) {
            if (ConnectionName::is($name, self::NAME)) {
                $this->database->purge($name);
            }
        }
    }
}
