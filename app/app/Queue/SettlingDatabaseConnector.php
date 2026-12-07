<?php

namespace App\Queue;

use Illuminate\Database\Connection;
use Illuminate\Queue\Connectors\DatabaseConnector;
use RuntimeException;

final class SettlingDatabaseConnector extends DatabaseConnector
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config)
    {
        $connection = $this->connections->connection($config['connection'] ?? null);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('The database queue needs a database connection of the framework.');
        }

        return new SettlingDatabaseQueue(
            $connection,
            $config['table'],
            $config['queue'],
            $config['retry_after'] ?? 60,
            $config['after_commit'] ?? null,
        );
    }
}
