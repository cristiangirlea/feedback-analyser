<?php

use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/server.php';

/*
 * Sign-in and sign-out of one account, truly at the same time: the sign-out runs in a second
 * process (sign_out_worker.php) while the test signs in through the application. Whichever
 * goes first, both must be answered. A lock taken out of order would make them wait on each
 * other until the database aborts one, which shows here as a 503 or as a failed worker.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    // Long enough to wait for the other side; a deadlock is detected well before it.
    DB::statement("set lock_timeout = '10s'");

    $this->person = actor(userAttributes: ['email' => 'person@example.test']);
    $this->signIn = fn () => call(null, 'POST', 'api/v1/login', ['email' => 'person@example.test', 'password' => UserFactory::PASSWORD]);

    // The test's own connection goes to the worker in its environment, with the server it must reach.
    $this->startSignOut = function (int $holdMs, array $environment = []) {
        $command = [PHP_BINARY, __DIR__.'/sign_out_worker.php', $this->person->workspace->id, $this->person->user->id, $this->person->tokenId, $holdMs];
        $this->worker = proc_open(array_map(strval(...), $command), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), concurrencyEnvironment(), $environment));
        $this->output = $pipes[1];

        return $this->worker;
    };

    // Reads the worker's steps until the given one and returns what follows its word; fails if it ends or stalls first.
    $this->waitFor = function (string $step): string {
        stream_set_timeout($this->output, 15);

        while (($line = fgets($this->output)) !== false) {
            [$word, $rest] = explode(' ', trim($line), 2) + [1 => ''];
            if ($word === $step) {
                return $rest;
            }

            expect(trim($line))->not->toStartWith('failed');
        }

        throw new RuntimeException("the sign-out never reached [{$step}]");
    };
});

afterEach(function () {
    if (is_resource($this->worker ?? null)) {
        proc_terminate($this->worker);
        proc_close($this->worker);
    }

    asOwner()->statement('truncate table users, workspaces restart identity cascade');
});

it('answers both when the sign-out holds its locks first: the sign-in waits, then succeeds', function () {
    ($this->startSignOut)(600);
    ($this->waitFor)('locked');

    $started = microtime(true);
    ($this->signIn)()->assertOk()->assertJsonStructure(['data' => ['token']]);
    $waited = microtime(true) - $started;

    ($this->waitFor)('done');

    // It really waited for the sign-out, and both took effect: the old token is revoked, a new one works.
    expect($waited)->toBeGreaterThan(0.3)
        ->and(everywhere('api_tokens')->where('id', $this->person->tokenId)->value('revoked_at'))->not->toBeNull()
        ->and(everywhere('api_tokens')->where('user_id', $this->person->user->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('answers both when the sign-in holds its first lock as the sign-out starts', function () {
    // The sign-out starts the moment the sign-in has taken its first lock, and the sign-in goes
    // on to insert its token only once PostgreSQL shows the sign-out waiting on it.
    $started = false;
    $blocked = false;
    $first = null;
    DB::listen(function (QueryExecuted $query) use (&$started, &$blocked, &$first): void {
        // Which of the workspace and membership rows sign-in locks first; every write takes the workspace first.
        if ($first === null && str_ends_with($query->sql, 'for update') && preg_match('/from "(workspaces|memberships)"/', $query->sql, $table) === 1) {
            $first = $table[1];
        }

        // The workspace row, not a rate-limit counter, which is locked before it.
        if (! $started && str_contains($query->sql, 'from "workspaces"') && str_ends_with($query->sql, 'for update')) {
            $started = true;
            $signIn = (int) DB::connection($query->connectionName)->selectOne('select pg_backend_pid() as pid')->pid;
            ($this->startSignOut)(0);
            $signOut = (int) ($this->waitFor)('started');

            // Bounded; the outcome is asserted after the request, where a failure reads plainly.
            $until = microtime(true) + 15;
            while (! ($blocked = (bool) asOwner()->selectOne('select ? = any(pg_blocking_pids(?)) as blocked', [$signIn, $signOut])->blocked) && microtime(true) < $until) {
                usleep(20_000);
            }
        }
    });

    $answer = ($this->signIn)();
    expect($first)->toBe('workspaces')
        ->and($started)->toBeTrue()
        ->and($blocked)->toBeTrue('the sign-out never waited on the sign-in');
    $answer->assertOk()->assertJsonStructure(['data' => ['token']]);

    ($this->waitFor)('done');

    expect(everywhere('api_tokens')->where('id', $this->person->tokenId)->value('revoked_at'))->not->toBeNull()
        ->and(everywhere('api_tokens')->where('user_id', $this->person->user->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('stops the sign-out worker before any application SQL when its connection reaches another server than the test checked', function () {
    $elsewhere = json_encode(array_merge(json_decode(concurrencyEnvironment()[CONCURRENCY_SERVER], true), ['system' => '0']), JSON_THROW_ON_ERROR);

    ($this->startSignOut)(0, [CONCURRENCY_SERVER => $elsewhere]);

    expect(trim((string) fgets($this->output)))->toBe('failed wrong-server')
        ->and(proc_close($this->worker))->toBe(2)
        ->and(everywhere('api_tokens')->where('id', $this->person->tokenId)->value('revoked_at'))->toBeNull();
});
