<?php

/*
 * The stub bridge over HTTP, as a router for PHP's built-in server, for the test that runs a
 * real queue worker in another process. STUB_BRIDGE_STATE names the state file; a lost answer
 * is held past the client's request timeout (STUB_BRIDGE_HOLD_MS) before it is sent. Each
 * request is written to STUB_BRIDGE_LOG as its method, path and status, which the test searches.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Tests\Support\StubBridge;

$bridge = new StubBridge((string) getenv('STUB_BRIDGE_STATE'));
$body = file_get_contents('php://input');
$method = (string) $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$answer = $bridge->handle($method, $path, $_SERVER['HTTP_AUTHORIZATION'] ?? null, $body === '' ? null : $body);

if ((string) getenv('STUB_BRIDGE_LOG') !== '') {
    file_put_contents((string) getenv('STUB_BRIDGE_LOG'), sprintf("%s %s %d %s\n", $method, $path, $answer['status'], $answer['fault'] ?? '-'), FILE_APPEND | LOCK_EX);
}

if ($answer['fault'] !== null) {
    usleep(((int) getenv('STUB_BRIDGE_HOLD_MS') ?: 1500) * 1000);
}

http_response_code($answer['status'] ?: 503);

foreach ($answer['headers'] as $name => $value) {
    header("{$name}: {$value}");
}

echo $answer['body'];
