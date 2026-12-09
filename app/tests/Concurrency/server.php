<?php

/*
 * The one connection the concurrency tests' worker processes may use: the parent resolves its
 * own, checks it, and hands both its settings and the server it reached to each worker, which
 * confirms the server before any application SQL. A backend pid means something on one server only.
 */

use Illuminate\Support\Facades\DB;

const CONCURRENCY_CONNECTION = 'CONCURRENCY_CONNECTION';
const CONCURRENCY_SERVER = 'CONCURRENCY_SERVER';

/**
 * Where a session really is: its database, and the server by address, port and cluster identifier.
 *
 * @return array{database: string, host: string, port: string, system: string}
 */
function concurrencyServerOf(PDO $pdo): array
{
    $row = $pdo->query("select current_database() as database, coalesce(host(inet_server_addr()), 'socket') as host,
        coalesce(inet_server_port(), 0) as port, (select system_identifier from pg_control_system()) as system")->fetch(PDO::FETCH_ASSOC);

    return array_map(strval(...), $row);
}

/**
 * For the parent: the environment that hands its default connection, as Laravel resolved it,
 * and the server that connection reached, to a worker.
 *
 * @return array{CONCURRENCY_CONNECTION: string, CONCURRENCY_SERVER: string}
 */
function concurrencyEnvironment(): array
{
    $connection = DB::connection();

    return [
        CONCURRENCY_CONNECTION => json_encode($connection->getConfig(), JSON_THROW_ON_ERROR),
        CONCURRENCY_SERVER => json_encode(concurrencyServerOf($connection->getPdo()), JSON_THROW_ON_ERROR),
    ];
}

/**
 * For a worker: the settings it was handed.
 *
 * @return array<string, mixed>
 */
function concurrencyConnection(): array
{
    return json_decode((string) getenv(CONCURRENCY_CONNECTION), true, 8, JSON_THROW_ON_ERROR);
}

// For a worker: null when its session is on the server the parent checked, otherwise what differs.
function concurrencyMismatch(PDO $pdo): ?string
{
    $expected = json_decode((string) getenv(CONCURRENCY_SERVER), true, 4, JSON_THROW_ON_ERROR);
    $actual = concurrencyServerOf($pdo);
    ksort($expected);
    ksort($actual);

    return $expected === $actual ? null : sprintf('expected %s, connected to %s', json_encode($expected), json_encode($actual));
}
