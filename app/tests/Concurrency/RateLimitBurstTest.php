<?php

use App\Models\Theme;
use App\Support\DatabaseRateLimiter;
use App\Support\RateBudget;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/themes.php';

/*
 * Every limit is exact when requests arrive together. Each burst is many more separate
 * processes (rate_limit_worker.php) than the limit allows, each with its own database session,
 * released at the same moment; exactly the limit may pass, at the start of a window and with one
 * attempt left. The counts are in PostgreSQL, as in the stack.
 */

const BURST_WORKERS = 16;
const BURST_LIMIT = 4;
const PLENTY = 1000;

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->person = actor(userAttributes: ['email' => 'person@example.test']);
    $this->limiter = app(DatabaseRateLimiter::class);

    /*
     * Starts every worker, waits until all are ready, releases them together and returns their
     * statuses. The limits, the token and the test's own connection go to each worker in its
     * environment, never on its command line.
     *
     * @param  array<string, int|string>  $limits  environment name => value
     * @param  list<string>  $tokens  given out in turn
     * @param  list<string>  $addresses  client addresses, given out in turn
     * @param  (Closure(list<array{pid: int, lockTimeout: int, statementTimeout: int, openedStatementTimeout: int}>): void)|null  $whileWaiting  runs once every worker has been released, before any answer is read, with each worker's session
     * @return list<int>
     */
    $this->burst = function (array $limits, string $method, string $uri, array $body, array $tokens = [''], array $addresses = ['127.0.0.1'], int $count = BURST_WORKERS, ?Closure $whileWaiting = null): array {
        $environment = array_merge(getenv(), concurrencyEnvironment(), array_map(strval(...), $limits));
        $workers = [];

        try {
            foreach (range(0, $count - 1) as $n) {
                $command = [PHP_BINARY, __DIR__.'/rate_limit_worker.php', $method, $uri, json_encode($body, JSON_THROW_ON_ERROR)];
                $own = $environment + ['BURST_TOKEN' => $tokens[$n % count($tokens)], 'BURST_ADDRESS' => $addresses[$n % count($addresses)]];
                $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $own);
                expect($process)->toBeResource();
                $workers[] = ['process' => $process, 'pipes' => $pipes];
            }

            // The error output is read only once a worker has failed: a live one keeps it open.
            $said = function (array $worker): string {
                proc_terminate($worker['process']);

                return (string) stream_get_contents($worker['pipes'][2], 2000);
            };

            $sessions = [];
            foreach ($workers as $worker) {
                if (preg_match('/^ready (\d+) (\d+) (\d+) (\d+)$/', trim((string) concurrencyLine($worker['pipes'][1], 60)), $ready) !== 1) {
                    throw new RuntimeException('a worker did not start: '.$said($worker));
                }
                $sessions[] = ['pid' => (int) $ready[1], 'lockTimeout' => (int) $ready[2], 'statementTimeout' => (int) $ready[3], 'openedStatementTimeout' => (int) $ready[4]];
            }

            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "go\n");
                fflush($worker['pipes'][0]);
            }

            if ($whileWaiting !== null) {
                $whileWaiting($sessions);
            }

            $statuses = [];
            foreach ($workers as $worker) {
                $line = trim((string) concurrencyLine($worker['pipes'][1], 60));
                if (! str_starts_with($line, 'status ')) {
                    throw new RuntimeException('a worker gave no answer: '.$said($worker));
                }
                $statuses[] = (int) substr($line, 7);
            }

            return $statuses;
        } catch (Throwable $e) {
            // Ended before they are joined: a worker waiting on a lock the caller still holds would never return.
            foreach ($workers as $worker) {
                proc_terminate($worker['process']);
            }

            throw $e;
        } finally {
            foreach ($workers as $worker) {
                foreach ($worker['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($worker['process']);
            }
        }
    };

    // How many of a burst got each status, by status.
    $this->tally = function (array $statuses): array {
        $counts = array_count_values($statuses);
        ksort($counts);

        return $counts;
    };
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces restart identity cascade');
});

// One identity field at a time set to what no session here reaches, so each comparison is proved on its own.
dataset('elsewhere', [
    'another database' => ['database', 'elsewhere_test'],
    'another address' => ['host', '192.0.2.1'],
    'another port' => ['port', '1'],
    'another cluster' => ['system', '0'],
]);

dataset('moments', [
    'at the start of a window' => [0],
    'with one attempt left' => [BURST_LIMIT - 1],
]);

it('lets exactly the token limit through', function (int $before) {
    $limits = ['LIMIT_API_PER_TOKEN' => BURST_LIMIT, 'LIMIT_API_PER_USER' => PLENTY];
    config(['limits.api.per_token' => BURST_LIMIT, 'limits.api.per_user' => PLENTY]);

    for ($i = 0; $i < $before; $i++) {
        call($this->person->token, 'GET', 'api/v1/me')->assertOk();
    }

    $statuses = ($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token]);

    expect(($this->tally)($statuses))->toBe([200 => BURST_LIMIT - $before, 429 => BURST_WORKERS - BURST_LIMIT + $before])
        // The admitted ones only: a refused request uses up no budget.
        ->and($this->limiter->attempts(md5('api'.'token:'.$this->person->tokenId)))->toBe(BURST_LIMIT);
})->with('moments');

it('lets exactly the person limit through across their tokens', function (int $before) {
    $limits = ['LIMIT_API_PER_TOKEN' => PLENTY, 'LIMIT_API_PER_USER' => BURST_LIMIT];
    config(['limits.api.per_token' => PLENTY, 'limits.api.per_user' => BURST_LIMIT]);
    $tokens = [$this->person->token];
    foreach (range(1, 3) as $n) {
        $tokens[] = tokenFor($this->person->workspace, $this->person->user, "token {$n}")->plainText;
    }

    for ($i = 0; $i < $before; $i++) {
        call($tokens[$i % count($tokens)], 'GET', 'api/v1/me')->assertOk();
    }

    $statuses = ($this->burst)($limits, 'GET', '/api/v1/me', [], $tokens);

    expect(($this->tally)($statuses))->toBe([200 => BURST_LIMIT - $before, 429 => BURST_WORKERS - BURST_LIMIT + $before]);
})->with('moments');

it('lets exactly the sign-in limit through', function (int $before) {
    $limits = ['LIMIT_AUTH_PER_EMAIL_AND_ADDRESS' => BURST_LIMIT, 'LIMIT_AUTH_PER_ADDRESS' => PLENTY, 'LIMIT_AUTH_PER_EMAIL' => PLENTY];
    config(['limits.auth.per_email_and_address' => BURST_LIMIT, 'limits.auth.per_address' => PLENTY, 'limits.auth.per_email' => PLENTY]);
    $credentials = ['email' => 'person@example.test', 'password' => UserFactory::PASSWORD];

    for ($i = 0; $i < $before; $i++) {
        call(null, 'POST', 'api/v1/login', $credentials)->assertOk();
    }

    $statuses = ($this->burst)($limits, 'POST', '/api/v1/login', $credentials);

    expect(($this->tally)($statuses))->toBe([200 => BURST_LIMIT - $before, 429 => BURST_WORKERS - BURST_LIMIT + $before]);
})->with('moments');

it('lets exactly the upload limit through', function (int $before) {
    $limits = ['LIMIT_API_PER_TOKEN' => PLENTY, 'LIMIT_API_PER_USER' => PLENTY, 'LIMIT_UPLOADS_PER_USER' => BURST_LIMIT];
    config(['limits.api.per_token' => PLENTY, 'limits.api.per_user' => PLENTY, 'limits.uploads.per_user' => BURST_LIMIT]);
    $uri = "api/v1/workspaces/{$this->person->workspace->id}/sources/".sourceIn($this->person->workspace)->id.'/imports';

    // Without a file: a request the limit lets through reaches validation and is refused there, with 422.
    for ($i = 0; $i < $before; $i++) {
        call($this->person->token, 'POST', $uri)->assertUnprocessable();
    }

    $statuses = ($this->burst)($limits, 'POST', '/'.$uri, [], [$this->person->token]);

    expect(($this->tally)($statuses))->toBe([422 => BURST_LIMIT - $before, 429 => BURST_WORKERS - BURST_LIMIT + $before]);
})->with('moments');

it('lets exactly the limit of bad tokens from one address be answered 401', function (int $before) {
    $limits = ['LIMIT_API_FAILED_AUTH_PER_ADDRESS' => BURST_LIMIT];
    config(['limits.api.failed_auth_per_address' => BURST_LIMIT]);
    $bad = 'fba_'.str_repeat('z', 12).'_'.str_repeat('Z', 48);

    for ($i = 0; $i < $before; $i++) {
        call($bad, 'GET', 'api/v1/me')->assertUnauthorized();
    }

    $statuses = ($this->burst)($limits, 'GET', '/api/v1/me', [], [$bad]);

    expect(($this->tally)($statuses))->toBe([401 => BURST_LIMIT - $before, 429 => BURST_WORKERS - BURST_LIMIT + $before])
        // A valid token from the same address is still served.
        ->and(call($this->person->token, 'GET', 'api/v1/me')->status())->toBe(200);
})->with('moments');

it('restarts the count when the window rolls over, without carrying the old one', function () {
    $limits = ['LIMIT_API_PER_TOKEN' => BURST_LIMIT, 'LIMIT_API_PER_USER' => PLENTY];
    $burst = fn (): array => ($this->tally)(($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token]));

    expect($burst())->toBe([200 => BURST_LIMIT, 429 => BURST_WORKERS - BURST_LIMIT]);

    // The window ends: its end is moved to the database's now, which is what a minute's wait comes to.
    asOwner()->update('update rate_limits set resets_at = clock_timestamp()');

    expect($burst())->toBe([200 => BURST_LIMIT, 429 => BURST_WORKERS - BURST_LIMIT])
        ->and($this->limiter->attempts(md5('api'.'token:'.$this->person->tokenId)))->toBe(BURST_LIMIT);
});

it('admits exactly one when the token and the person each have one slot left, and charges neither for the rest', function (int $count) {
    $limits = ['LIMIT_API_PER_TOKEN' => 3, 'LIMIT_API_PER_USER' => 5];
    config(['limits.api.per_token' => 3, 'limits.api.per_user' => 5]);
    $second = tokenFor($this->person->workspace, $this->person->user, 'second')->plainText;

    // The token at 2 of 3, the person at 4 of 5.
    foreach ([$this->person->token, $this->person->token, $second, $second] as $token) {
        call($token, 'GET', 'api/v1/me')->assertOk();
    }

    $statuses = ($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], $count);

    expect(($this->tally)($statuses))->toBe([200 => 1, 429 => $count - 1])
        ->and($this->limiter->attempts(md5('api'.'token:'.$this->person->tokenId)))->toBe(3)
        ->and($this->limiter->attempts(md5('api'.'user:'.$this->person->user->id)))->toBe(5);
})->with(['two at once' => [2], 'a burst' => [BURST_WORKERS]]);

it('keeps one address from using up an email for the others beyond its own budget, and holds the email cap across addresses', function () {
    $limits = ['LIMIT_AUTH_PER_EMAIL_AND_ADDRESS' => 2, 'LIMIT_AUTH_PER_ADDRESS' => PLENTY, 'LIMIT_AUTH_PER_EMAIL' => 6];
    config(['limits.auth.per_email_and_address' => 2, 'limits.auth.per_address' => PLENTY, 'limits.auth.per_email' => 6]);
    $wrong = ['email' => 'person@example.test', 'password' => 'not-the-password'];
    $email = fn (string $address): int => $this->limiter->attempts(md5('auth'.'email:person@example.test|'.$address));
    $address = fn (string $address): int => $this->limiter->attempts(md5('auth'.'address:'.$address));
    $everywhere = fn (): int => $this->limiter->attempts(md5('auth'.'email-anywhere:person@example.test'));

    // One address at full speed: its own two credential checks, and no more of the email's six.
    $statuses = ($this->burst)($limits, 'POST', '/api/v1/login', $wrong, [''], ['203.0.113.10']);
    expect(($this->tally)($statuses))->toBe([401 => 2, 429 => BURST_WORKERS - 2])
        ->and($everywhere())->toBe(2)
        ->and($address('203.0.113.10'))->toBe(BURST_WORKERS);

    // Eight more addresses, two requests each: their own budgets would take sixteen, the email has four left.
    $spread = array_map(fn (int $n): string => '203.0.113.'.(20 + $n), range(0, 7));
    $statuses = ($this->burst)($limits, 'POST', '/api/v1/login', $wrong, [''], $spread);

    expect(($this->tally)($statuses))->toBe([401 => 4, 429 => BURST_WORKERS - 4])
        ->and($everywhere())->toBe(6)
        ->and(array_sum(array_map($email, $spread)))->toBe(4)
        ->and(max(array_map($email, $spread)))->toBeLessThanOrEqual(2)
        // Every request passed the address budget, which is charged on its own.
        ->and(array_sum(array_map($address, $spread)))->toBe(BURST_WORKERS)
        ->and($email('203.0.113.10'))->toBe(2);
});

it('opens the next window from when a held counter is released, not from when the requests arrived', function () {
    $limits = ['LIMIT_API_PER_TOKEN' => BURST_LIMIT, 'LIMIT_API_PER_USER' => PLENTY];
    config(['limits.api.per_token' => BURST_LIMIT, 'limits.api.per_user' => PLENTY]);
    $stored = hash_hmac('sha256', md5('api'.'token:'.$this->person->tokenId), config('app.key'));
    $micros = fn (string $sql, array $bindings = []): int => (int) asOwner()->selectOne($sql, $bindings)->n;

    foreach (range(1, BURST_LIMIT) as $n) {
        call($this->person->token, 'GET', 'api/v1/me')->assertOk();
    }

    // The full window ends two seconds from now; the counter is held until after that.
    asOwner()->update("update rate_limits set resets_at = clock_timestamp() + interval '2 seconds' where key = ?", [$stored]);
    asOwner()->beginTransaction();
    $moment = new stdClass;

    try {
        asOwner()->select('select 1 from rate_limits where key = ? for update', [$stored]);

        $statuses = ($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], BURST_WORKERS, function () use ($stored, $micros, $moment): void {
            $until = microtime(true) + 30;

            // Every worker waits on a lock, then the window ends while they wait.
            while ($micros('select count(distinct pid) as n from pg_locks where not granted') < BURST_WORKERS
                || $micros('select (clock_timestamp() > resets_at + interval \'500 milliseconds\')::int as n from rate_limits where key = ?', [$stored]) === 0) {
                if (microtime(true) > $until) {
                    // Released before the workers are joined, so a failure reports instead of waiting on this lock for ever.
                    asOwner()->rollBack();

                    throw new RuntimeException('the workers did not all wait on the held counter');
                }
                usleep(50_000);
            }

            $moment->released = $micros('select (extract(epoch from clock_timestamp()) * 1000000)::bigint as n');
            asOwner()->commit();
        });
    } finally {
        if (asOwner()->transactionLevel() > 0) {
            asOwner()->rollBack();
        }
    }

    $row = asOwner()->selectOne('select hits, (extract(epoch from resets_at) * 1000000)::bigint as resets_at from rate_limits where key = ?', [$stored]);

    expect(($this->tally)($statuses))->toBe([200 => BURST_LIMIT, 429 => BURST_WORKERS - BURST_LIMIT])
        ->and((int) $row->hits)->toBe(BURST_LIMIT)
        // A full minute from the release, by the database's clock.
        ->and((int) $row->resets_at)->toBeGreaterThanOrEqual($moment->released + 60_000_000);
});

it('leaves nothing charged or locked when PostgreSQL rejects a counter part-way, so the next process reserves the same pair', function () {
    $limits = ['LIMIT_API_PER_TOKEN' => PLENTY, 'LIMIT_API_PER_USER' => PLENTY];
    config(['limits.api.per_token' => PLENTY, 'limits.api.per_user' => PLENTY]);
    $keys = [md5('api'.'token:'.$this->person->tokenId), md5('api'.'user:'.$this->person->user->id)];
    $hits = fn (): array => array_map(fn (string $key): int => $this->limiter->attempts($key), $keys);
    // The counter locked and updated second; the first one's update goes through before this one fails.
    $second = max(array_map(fn (string $key): string => hash_hmac('sha256', $key, config('app.key')), $keys));
    $drop = function (): void {
        asOwner()->statement('drop trigger if exists test_reject_counter on rate_limits');
        asOwner()->statement('drop function if exists test_reject_counter()');
    };

    call($this->person->token, 'GET', 'api/v1/me')->assertOk();
    expect($hits())->toBe([1, 1]);

    try {
        asOwner()->statement(sprintf(<<<'SQL'
            create function test_reject_counter() returns trigger language plpgsql as $$
            begin
                if new.key = '%s' then
                    raise exception 'rejected for the test';
                end if;
                return new;
            end $$
            SQL, $second));
        asOwner()->statement('create trigger test_reject_counter before update on rate_limits for each row execute function test_reject_counter()');

        call($this->person->token, 'GET', 'api/v1/me')->assertStatus(500);

        expect($hits())->toBe([1, 1])
            ->and(DB::connection()->transactionLevel())->toBe(0);

        $drop();

        // Another process takes both locks and commits: nothing was left held.
        expect(($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], 1))->toBe([200])
            ->and($hits())->toBe([2, 2]);
    } finally {
        $drop();
    }
});

it('keeps the address charge when the email stage of a sign-in fails at the database, and charges neither email counter', function () {
    $credentials = ['email' => 'person@example.test', 'password' => UserFactory::PASSWORD];
    $address = md5('auth'.'address:127.0.0.1');
    $emails = [md5('auth'.'email:person@example.test|127.0.0.1'), md5('auth'.'email-anywhere:person@example.test')];
    $hits = fn (array $keys): array => array_map(fn (string $key): int => $this->limiter->attempts($key), $keys);
    // The email counters as stored, in the order they are locked and updated.
    $stored = array_map(fn (string $key): string => hash_hmac('sha256', $key, config('app.key')), $emails);
    sort($stored);
    [$first, $second] = $stored;
    $drop = function (): void {
        asOwner()->statement('drop trigger if exists test_reject_counter on rate_limits');
        asOwner()->statement('drop function if exists test_reject_counter()');
    };

    call(null, 'POST', 'api/v1/login', $credentials)->assertOk();
    expect($hits([$address, ...$emails]))->toBe([1, 1, 1]);

    try {
        // A state of its own, so the failure seen below is this trigger's and no other fault's.
        asOwner()->statement(sprintf(<<<'SQL'
            create function test_reject_counter() returns trigger language plpgsql as $$
            begin
                if new.key = '%s' then
                    raise exception 'rejected for the test' using errcode = 'ZT001';
                end if;
                return new;
            end $$
            SQL, $second));
        asOwner()->statement('create trigger test_reject_counter before update on rate_limits for each row execute function test_reject_counter()');

        // Only an update that went through raises this event.
        $updated = [];
        DB::listen(function (QueryExecuted $query) use (&$updated): void {
            if (str_starts_with($query->sql, 'update rate_limits set hits')) {
                $updated[] = end($query->bindings);
            }
        });
        Exceptions::fake();

        call(null, 'POST', 'api/v1/login', $credentials)->assertStatus(500);

        // The first email update ran and the second failed in the trigger, so the rollback undid a real write.
        expect(array_values(array_intersect($updated, $stored)))->toBe([$first]);
        Exceptions::assertReported(function (QueryException $e) use ($second): bool {
            $bindings = $e->getBindings();

            return ($e->errorInfo[0] ?? null) === 'ZT001' && end($bindings) === $second;
        });

        // The address stage committed on its own before the email stage began.
        expect($hits([$address]))->toBe([2])
            ->and($hits($emails))->toBe([1, 1])
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        $drop();
    }
});

it('refuses to run a burst worker whose connection reaches another server than the test checked, naming only what differs', function (string $field, string $value) {
    $tokenKey = md5('api'.'token:'.$this->person->tokenId);
    $elsewhere = json_encode(array_merge(json_decode(concurrencyEnvironment()[CONCURRENCY_SERVER], true), [$field => $value]), JSON_THROW_ON_ERROR);
    $before = $this->limiter->attempts($tokenKey);
    $refusal = null;

    try {
        ($this->burst)([CONCURRENCY_SERVER => $elsewhere], 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], 1);
    } catch (RuntimeException $e) {
        $refusal = $e->getMessage();
    }

    // The whole message: the field's name and no value of either side.
    expect($refusal)->toBe("a worker did not start: wrong server, differs in: {$field}")
        ->and($this->limiter->attempts($tokenKey))->toBe($before);
})->with('elsewhere');

it('runs a burst worker on the connection it was handed, not on the database settings it inherits', function () {
    $tokenKey = md5('api'.'token:'.$this->person->tokenId);
    $before = $this->limiter->attempts($tokenKey);
    // Nothing listens on port 1, so a worker that used these could not answer at all.
    $inherited = ['DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => 'unusable_test', 'DB_USERNAME' => 'unusable', 'DB_PASSWORD' => 'unusable'];
    expect(fn () => new PDO('pgsql:host=127.0.0.1;port=1;dbname=unusable_test;connect_timeout=5', 'unusable', 'unusable'))->toThrow(PDOException::class);

    expect(($this->burst)($inherited, 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], 1))->toBe([200])
        ->and($this->limiter->attempts($tokenKey))->toBe($before + 1);
});

it('locks a counter whose winning row is swept between the lost insert and the second look, or names the fault past its tries', function (int $vanishings, bool $locked) {
    config(['database.connections.second' => config('database.connections.pgsql')]);
    $other = DB::connection('second');
    $stored = hash_hmac('sha256', 'swept', config('app.key'));
    $state = 'look';

    // Another session inserts the row after the first look, and deletes it after the lost insert.
    DB::listen(function (QueryExecuted $query) use ($other, $stored, &$state, &$vanishings): void {
        if ($query->connectionName === 'second' || ($query->bindings[0] ?? null) !== $stored) {
            return;
        }

        $sql = trim($query->sql);
        if ($state === 'look' && $vanishings > 0 && str_starts_with($sql, 'select hits')) {
            $other->insert("insert into rate_limits (key, hits, resets_at) values (?, 1, clock_timestamp() - interval '1 second')", [$stored]);
            $state = 'inserted';
        } elseif ($state === 'inserted' && str_starts_with($sql, 'insert into rate_limits')) {
            $other->delete('delete from rate_limits where key = ?', [$stored]);
            $vanishings--;
            $state = 'swept';
        } elseif ($state === 'swept' && str_starts_with($sql, 'select hits')) {
            $state = 'look';
        }
    });

    $reserve = fn () => $this->limiter->reserve([new RateBudget('swept', 5, 60)]);

    if ($locked) {
        expect($reserve()->admitted)->toBeTrue();
    } else {
        expect($reserve)->toThrow(RuntimeException::class, 'could not be locked');
    }

    expect(DB::connection()->transactionLevel())->toBe(0)
        ->and($vanishings)->toBe(0)
        ->and(asOwner()->table('rate_limits')->where('key', $stored)->value('hits'))->toBe($locked ? 1 : null);
})->with([
    'once, then locked on the next try' => [1, true],
    'on every try' => [3, false],
]);

it('ends every worker of a burst when it fails while they wait on a held lock, so the lock can be released', function () {
    // Longer than the bound: a worker that was not ended cannot leave by itself in time, so the test fails rather than hangs.
    $lockTimeoutMs = 30_000;
    $bound = 15;
    // Each session opens with a statement timeout shorter than the bound, which the worker must turn off.
    $openedStatementMs = 2_000;
    $limits = ['LIMIT_API_PER_TOKEN' => PLENTY, 'LIMIT_API_PER_USER' => PLENTY, 'BURST_LOCK_TIMEOUT' => $lockTimeoutMs, 'PGOPTIONS' => "-c statement_timeout={$openedStatementMs}"];
    $stored = hash_hmac('sha256', md5('api'.'token:'.$this->person->tokenId), config('app.key'));
    call($this->person->token, 'GET', 'api/v1/me')->assertOk();

    asOwner()->beginTransaction();
    $started = microtime(true);
    // An object, since the arrow function around the burst would copy an array.
    $seen = new ArrayObject;

    try {
        asOwner()->select('select 1 from rate_limits where key = ? for update', [$stored]);
        $holder = (int) asOwner()->selectOne('select pg_backend_pid() as pid')->pid;

        expect(fn () => ($this->burst)($limits, 'GET', '/api/v1/me', [], [$this->person->token], ['127.0.0.1'], 4, function (array $sessions) use ($holder, $lockTimeoutMs, $openedStatementMs, $started, $bound, $seen): void {
            $seen->exchangeArray($sessions);
            if (array_values(array_unique(array_column($sessions, 'lockTimeout'))) !== [$lockTimeoutMs]) {
                throw new RuntimeException('a worker runs with another lock_timeout');
            }
            if (array_values(array_unique(array_column($sessions, 'openedStatementTimeout'))) !== [$openedStatementMs]) {
                throw new RuntimeException('a worker did not open with the statement_timeout it was given');
            }
            // Only the lock timeout bounds a wait, and it is longer than the bound: no statement timeout may end one sooner.
            if (array_values(array_unique(array_column($sessions, 'statementTimeout'))) !== [0]) {
                throw new RuntimeException('a worker runs with a statement_timeout');
            }

            // Each worker waits only on the test's lock or on a worker queued behind it, and one waits on the test's directly.
            $pids = implode(',', array_map(intval(...), array_column($sessions, 'pid')));
            $stuck = "select bool_and(cardinality(blockers) > 0 and blockers <@ array[{$holder},{$pids}]) and bool_or({$holder} = any(blockers)) as stuck
                from (select pg_blocking_pids(worker) as blockers from unnest(array[{$pids}]) as worker) waiting";
            while (! asOwner()->selectOne($stuck)->stuck) {
                if (microtime(true) - $started > $bound) {
                    throw new RuntimeException('the workers never all waited on the test\'s lock');
                }
                usleep(50_000);
            }

            throw new RuntimeException('failed while the workers wait');
        }))->toThrow(RuntimeException::class, 'failed while the workers wait');
    } finally {
        asOwner()->rollBack();
    }

    expect($seen)->toHaveCount(4)
        ->and(microtime(true) - $started)->toBeLessThan($bound);
});

it('lets only one of two simultaneous theme edits commit', function () {
    $workspace = $this->person->workspace;
    $theme = themeFrom($workspace, [segmentIn($workspace, 'Parcel', axis(0))], Theme::PROPOSED);
    $uri = '/'.themeUrl($this->person, $theme->id).'/accept';
    $statuses = ($this->burst)([], 'POST', $uri, ['version' => $theme->version], [$this->person->token], ['127.0.0.1'], 2);
    expect(($this->tally)($statuses))->toBe([200 => 1, 409 => 1])
        ->and(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(1)
        ->and(everywhere('themes')->value('version'))->toBe($theme->version + 1);
});
