<?php

/*
 * The one connection the concurrency tests' worker processes may use: the parent resolves its
 * own, checks it, and hands both its settings and the server it reached to each worker, which
 * confirms the server before any application SQL. A backend pid means something on one server only.
 */

use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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

/*
 * For a worker: null when its session is on the server the parent checked, otherwise a fixed
 * refusal that names the fields that differ and none of their values, which are connection details.
 */
function concurrencyMismatch(PDO $pdo): ?string
{
    $expected = json_decode((string) getenv(CONCURRENCY_SERVER), true, 4, JSON_THROW_ON_ERROR);
    $actual = concurrencyServerOf($pdo);
    $differ = array_values(array_filter(
        ['database', 'host', 'port', 'system'],
        fn (string $field): bool => ! isset($expected[$field]) || (string) $expected[$field] !== $actual[$field],
    ));

    return $differ === [] ? null : 'wrong server, differs in: '.implode(', ', $differ);
}

/*
 * For the parent: the next line a worker writes, or null once the bound passes first or the
 * worker closes its output. A pipe ignores stream_set_timeout, so the wait is a select.
 *
 * @param  resource  $stream
 */
function concurrencyLine($stream, float $seconds): ?string
{
    $until = microtime(true) + $seconds;

    while (($left = $until - microtime(true)) > 0) {
        $read = [$stream];
        $none = null;
        $ready = stream_select($read, $none, $none, (int) $left, (int) (fmod($left, 1) * 1_000_000));
        if ($ready === false) {
            return null;
        }
        if ($ready > 0) {
            $line = fgets($stream);

            return $line === false ? null : $line;
        }
    }

    return null;
}

function reviewWorker(string $token, array $request, Closure $exercise): void
{
    $process = proc_open([PHP_BINARY, __DIR__.'/tool_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, array_merge(getenv(), concurrencyEnvironment()));
    expect($process)->toBeResource();
    try {
        $pid = (int) concurrencyLine($pipes[1], 30);
        expect($pid)->toBeGreaterThan(0);
        fwrite($pipes[0], $token."\n".json_encode($request, JSON_THROW_ON_ERROR)."\n");
        $exercise($pid, fn () => trim((string) concurrencyLine($pipes[1], 30)), fn () => fwrite($pipes[0], "go\n"));
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
}

/**
 * Starts an erase in a process of its own and returns what waits for its end. Given a session, the
 * erase has deleted everything by the return, and commits once that session waits for it.
 */
function startErase(object $owner, ?int $waiter = null): Closure
{
    $process = proc_open([PHP_BINARY, __DIR__.'/erase_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, array_merge(getenv(), concurrencyEnvironment()));
    expect($process)->toBeResource();
    $body = ['name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD];
    fwrite($pipes[0], json_encode([$owner->workspace->id, $owner->token, $body, Storage::disk('uploads')->path(''), $waiter], JSON_THROW_ON_ERROR)."\n");
    if ($waiter !== null) {
        expect(concurrencyLine($pipes[1], 15))->toBe("held\n");
    }

    return function () use ($process, $pipes): void {
        try {
            expect(concurrencyLine($pipes[1], 15))->toBe("204\n");
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    };
}

function competingErase(object $owner, ?Closure $worker = null): void
{
    $finish = startErase($owner, $worker === null ? null : (int) DB::scalar('select pg_backend_pid()'));
    try {
        if ($worker !== null) {
            $worker();
        }
    } finally {
        $finish();
    }
}

/**
 * Runs the work with an erase that reaches the erasure lock first, or only once the work is
 * about to write its record.
 */
function eraseAround(object $owner, string $first, string $insert, Closure $work): mixed
{
    $finish = null;
    $started = false;
    $waited = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($owner, $first, $insert, &$finish, &$started, &$waited): void {
        if ($started || ! str_contains($sql, $first === 'erase' ? 'lock_shared(' : $insert)) {
            return;
        }
        $started = true;
        if ($first === 'erase') {
            $finish = startErase($owner, (int) DB::scalar('select pg_backend_pid()'));
            $waited = true;

            return;
        }
        $finish = startErase($owner);
        $until = microtime(true) + 15;
        do {
            $waited = DB::scalar("select exists (select from pg_locks where locktype = 'advisory' and mode = 'ExclusiveLock' and not granted)");
        } while (! $waited && microtime(true) < $until);
    });
    try {
        return $work();
    } finally {
        expect($started)->toBeTrue()->and($waited)->toBeTrue();
        $finish();
    }
}
