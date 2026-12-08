<?php

/*
 * A second process for RateLimitBurstTest: one request through the application's HTTP kernel,
 * as a PHP-FPM worker would handle it. It boots and opens its database session first, prints
 * `ready`, and sends the request only when a line arrives on its input, so every worker of a
 * burst goes at the same moment. It prints `status <code>` and nothing else.
 *
 * Arguments: method, uri, JSON body. The limits, the bearer token in BURST_TOKEN (empty for
 * none) and the client address in BURST_ADDRESS come from the environment, so no token is on a
 * command line.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

[, $method, $uri, $body] = $argv;
$token = (string) getenv('BURST_TOKEN');
$address = (string) (getenv('BURST_ADDRESS') ?: '127.0.0.1');

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->make('db')->connection()->getPdo();

echo 'ready', PHP_EOL;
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
