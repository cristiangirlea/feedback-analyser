<?php

/*
 * The stub bridge over HTTP, as a router for PHP's built-in server, for the test that runs a
 * real queue worker in another process. STUB_BRIDGE_STATE names the state file; a lost answer
 * is held past the client's request timeout (STUB_BRIDGE_HOLD_MS) before it is sent.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Tests\Support\StubBridge;

$bridge = new StubBridge((string) getenv('STUB_BRIDGE_STATE'));
$body = file_get_contents('php://input');
$answer = $bridge->handle(
    (string) $_SERVER['REQUEST_METHOD'],
    (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH),
    $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    $body === '' ? null : $body,
);

if ($answer['fault'] !== null) {
    usleep(((int) getenv('STUB_BRIDGE_HOLD_MS') ?: 1500) * 1000);
}

http_response_code($answer['status'] ?: 503);

foreach ($answer['headers'] as $name => $value) {
    header("{$name}: {$value}");
}

echo $answer['body'];
