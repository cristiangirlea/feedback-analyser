<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * How deep in transactions every open connection is, under whatever name it was asked for, and
 * the way back to that depth. Used around a job and around its failure hook, which must leave
 * no transaction open on any of them.
 */
final class OpenTransactions
{
    /**
     * @return array<string, int> depth by the name the connection is kept under
     */
    public static function depths(): array
    {
        return array_map(fn (Connection $connection): int => $connection->transactionLevel(), DB::getConnections());
    }

    /**
     * @param  array<string, int>  $depths
     */
    public static function rollBackTo(array $depths): void
    {
        foreach (DB::getConnections() as $name => $connection) {
            while ($connection->transactionLevel() > ($depths[$name] ?? 0)) {
                $connection->rollBack();
            }
        }
    }
}
