<?php

/*
 * A second process for RateLimitBurstTest: one request through the application's HTTP kernel,
 * as a PHP-FPM worker would handle it. It boots, opens its database session on the connection
 * the test hands it (server.php) and confirms the server, prints `ready <backend pid>
 * <lock_timeout in ms> <statement_timeout in ms> <statement_timeout it opened with, in ms>`, and
 * sends the request only when a line
 * arrives on its input, so every worker of a burst goes at the same moment. Then it prints `status <code>`.
 *
 * Arguments: method, uri, JSON body. The limits, the bearer token in BURST_TOKEN (empty for
 * none), the client address in BURST_ADDRESS and an optional session lock_timeout in ms in
 * BURST_LOCK_TIMEOUT come from the environment, so no token is on a command line.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

[, $method, $uri, $body] = $argv;
$token = (string) getenv('BURST_TOKEN');
$address = (string) (getenv('BURST_ADDRESS') ?: '127.0.0.1');

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/server.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// The test's connection, not whatever local settings this boot read.
$name = $app->make('config')->get('database.default');
$app->make('config')->set("database.connections.{$name}", concurrencyConnection());
$app->make('db')->purge($name);
$db = $app->make('db')->connection($name);

if (($mismatch = concurrencyMismatch($db->getPdo())) !== null) {
    fwrite(STDERR, $mismatch);
    exit(2);
}

// What the session opened with, before this worker sets anything, so a test can see the reset take effect.
$opened = $db->selectOne("select setting from pg_settings where name = 'statement_timeout'")->setting;

if (getenv('BURST_LOCK_TIMEOUT') !== false) {
    $db->statement("select set_config('lock_timeout', ?, false)", [(string) (int) getenv('BURST_LOCK_TIMEOUT')]);
}
// Off, so only the lock timeout or the test can end a wait.
$db->statement("select set_config('statement_timeout', '0', false)");
// What the session really has, so a test can rely on it and find this worker in PostgreSQL.
$session = $db->selectOne("select pg_backend_pid() as pid, (select setting from pg_settings where name = 'lock_timeout') as lock_ms,
    (select setting from pg_settings where name = 'statement_timeout') as statement_ms");

echo 'ready ', $session->pid, ' ', $session->lock_ms, ' ', $session->statement_ms, ' ', $opened, PHP_EOL;
flush();

if (fgets(STDIN) === false) {
    exit(1);
}

$server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $address];
if ($token !== '') {
    $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
}

$request = Request::create($uri, $method, [], [], [], $server, $body);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

echo 'status ', $response->getStatusCode(), PHP_EOL;
