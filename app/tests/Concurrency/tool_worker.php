<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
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
$app->make('config')->set('agent.tool_calls_per_run', 1);
echo $pdo->query('select pg_backend_pid()')->fetchColumn()."\n";
$token = trim((string) fgets(STDIN));
$request = Request::create('/internal/v1/tools/theme_stats', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
], json_encode(['theme_id' => (int) $argv[1]], JSON_THROW_ON_ERROR));
$response = $app->make(HttpKernel::class)->handle($request);
echo $response->getStatusCode()."\n";
