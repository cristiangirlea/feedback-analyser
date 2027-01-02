<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/server.php';

$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db');
$name = $db->getDefaultConnection();
$app->make('config')->set("database.connections.{$name}", concurrencyConnection());
$db->purge($name);
$pdo = $db->connection()->getPdo();
if (concurrencyMismatch($pdo) !== null || ! str_ends_with(concurrencyServerOf($pdo)['database'], '_test')) {
    exit(2);
}
if (isset($argv[1])) {
    $app->make('config')->set('agent.tool_calls_per_run', 1);
}
echo $pdo->query('select pg_backend_pid()')->fetchColumn()."\n";
$token = trim((string) fgets(STDIN));
[$method, $uri, $body] = isset($argv[1])
    ? ['POST', '/internal/v1/tools/theme_stats', ['theme_id' => (int) $argv[1]]]
    : json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if ($uri === '/internal/v1/tools/get_comment') {
    $db->listen(function (QueryExecuted $query) {
        if (str_starts_with($query->sql, 'select * from "comments"')
            || str_starts_with($query->sql, 'insert into "agent_run_sources"') || str_starts_with($query->sql, 'update "agent_run_sources"')) {
            echo str_starts_with($query->sql, 'select') ? "read\n" : "recorded\n";
            fgets(STDIN);
        }
    });
}
$request = Request::create($uri, $method, [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
], json_encode($body, JSON_THROW_ON_ERROR));
$response = $app->make(HttpKernel::class)->handle($request);
echo $response->getStatusCode()."\n";
if (! isset($argv[1])) {
    $answer = json_decode($response->getContent(), true);
    echo json_encode(array_intersect_key($answer, array_flip(['code', 'revision', 'message'])))."\n";
}
