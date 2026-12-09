<?php

use App\Providers\AppServiceProvider;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('answers the liveness probe without a token', function () {
    call(null, 'GET', 'healthz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('answers the readiness probe when the database answers', function () {
    call(null, 'GET', 'readyz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('reports not ready, without detail, when the database cannot be reached', function () {
    DB::listen(function (QueryExecuted $query): void {
        if ($query->sql === 'select 1') {
            throw new RuntimeException('connection refused by db.example.invalid');
        }
    });

    call(null, 'GET', 'readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
});

it('reports not ready without a usable application key', function (string $key) {
    config(['app.key' => $key]);

    call(null, 'GET', 'readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
})->with(['empty' => [''], 'too short' => ['base64:c2hvcnQ=']]);

it('refuses to serve without a usable application key, while a console command still runs', function () {
    config(['app.key' => '']);
    $serving = fn (bool $serving) => (fn () => $this->isRunningInConsole = ! $serving)->call($this->app);

    expect(fn () => (new AppServiceProvider($this->app))->register())->not->toThrow(RuntimeException::class);

    $serving(true);
    try {
        expect(fn () => (new AppServiceProvider($this->app))->register())->toThrow(RuntimeException::class, 'APP_KEY is empty or not a valid key');
    } finally {
        $serving(false);
    }
});

/**
 * One GET to a web server of its own, started for it with the given application key: a fresh
 * process that boots the application for that request, as a web server's worker does.
 *
 * @return array{int, string}
 */
function getFromFreshServer(string $key, string $uri): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", base_path('public/index.php')],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        base_path(),
        ['APP_KEY' => $key] + getenv(),
    );
    expect($server)->toBeResource();

    try {
        $until = microtime(true) + 15;
        while (($connection = @fsockopen('127.0.0.1', $port, $code, $message, 1)) === false) {
            if (microtime(true) > $until) {
                throw new RuntimeException('the web server did not start');
            }
            usleep(100_000);
        }
        fclose($connection);

        $body = (string) file_get_contents("http://127.0.0.1:{$port}/{$uri}", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 15]]));
        preg_match('{^HTTP/\S+ (\d{3})}', (string) (http_get_last_response_headers()[0] ?? ''), $status);

        return [(int) ($status[1] ?? 0), $body];
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

it('answers 503 to a fresh web request without a usable application key', function (string $key) {
    // The same server with a usable key answers, so the 503 is the key's doing.
    expect(getFromFreshServer(config('app.key'), 'healthz'))->toBe([200, '{"status":"ok"}'])
        ->and(getFromFreshServer($key, 'readyz'))->toBe([503, '{"message":"Server Error"}'])
        ->and(getFromFreshServer($key, 'healthz')[0])->toBe(503);
})->with(['empty' => [''], 'too short' => ['base64:c2hvcnQ=']]);

it('runs a console command in a fresh process without an application key', function () {
    $console = proc_open([PHP_BINARY, 'artisan', 'route:list', '--path=readyz'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_KEY' => ''] + getenv());
    expect($console)->toBeResource();
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($console))->toBe(0)
        ->and($output)->toContain('readyz');
});

it('answers an unknown address as JSON', function () {
    call(null, 'GET', 'no-such-page')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
});
