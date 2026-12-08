<?php

use App\Support\DatabaseRateLimiter;
use Database\Factories\UserFactory;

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
     * statuses. The limits and the token go to each worker in its environment, never on its
     * command line.
     *
     * @param  array<string, int>  $limits  environment name => value
     * @param  list<string>  $tokens  given out in turn
     * @return list<int>
     */
    $this->burst = function (array $limits, string $method, string $uri, array $body, array $tokens = ['']): array {
        $environment = array_merge(getenv(), array_map(strval(...), $limits));
        $workers = [];

        try {
            foreach (range(0, BURST_WORKERS - 1) as $n) {
                $command = [PHP_BINARY, __DIR__.'/rate_limit_worker.php', $method, $uri, json_encode($body, JSON_THROW_ON_ERROR)];
                $own = $environment + ['BURST_TOKEN' => $tokens[$n % count($tokens)]];
                $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $own);
                expect($process)->toBeResource();
                stream_set_timeout($pipes[1], 60);
                $workers[] = ['process' => $process, 'pipes' => $pipes];
            }

            // The error output is read only once a worker has failed: a live one keeps it open.
            $said = function (array $worker): string {
                proc_terminate($worker['process']);

                return (string) stream_get_contents($worker['pipes'][2], 2000);
            };

            foreach ($workers as $worker) {
                if (trim((string) fgets($worker['pipes'][1])) !== 'ready') {
                    throw new RuntimeException('a worker did not start: '.$said($worker));
                }
            }

            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "go\n");
                fflush($worker['pipes'][0]);
            }

            $statuses = [];
            foreach ($workers as $worker) {
                $line = trim((string) fgets($worker['pipes'][1]));
                if (! str_starts_with($line, 'status ')) {
                    throw new RuntimeException('a worker gave no answer: '.$said($worker));
                }
                $statuses[] = (int) substr($line, 7);
            }

            return $statuses;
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
        // Every request counted, the refused ones too.
        ->and($this->limiter->attempts(md5('api'.'token:'.$this->person->tokenId)))->toBe($before + BURST_WORKERS);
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

    // The window ends: its end is moved to this second, which is what a minute's wait comes to.
    asOwner()->update('update rate_limits set resets_at = ?', [time()]);

    expect($burst())->toBe([200 => BURST_LIMIT, 429 => BURST_WORKERS - BURST_LIMIT])
        ->and($this->limiter->attempts(md5('api'.'token:'.$this->person->tokenId)))->toBe(BURST_WORKERS);
});
