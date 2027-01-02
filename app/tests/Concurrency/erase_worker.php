<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/server.php';

$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();
$name = DB::getDefaultConnection();
config(["database.connections.{$name}" => concurrencyConnection()]);
DB::purge($name);
$pdo = DB::connection()->getPdo();
if (concurrencyMismatch($pdo) !== null || ! str_ends_with(concurrencyServerOf($pdo)['database'], '_test')) {
    exit(2);
}

[$id, $token, $body, $disk, $worker] = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['filesystems.disks.uploads.root' => $disk]);
DB::statement("set lock_timeout = '4s'");
if ($worker !== null) {
    DB::beginTransaction();
    DB::select("select set_config('app.workspace_id', ?, true)", [(string) $id]);
    if (DB::scalar('select id from workspaces where id = ? for update', [$id]) !== $id) {
        exit(3);
    }
    echo "held\n";
    $until = microtime(true) + 10;
    do {
        $blocked = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$worker]);
    } while (! $blocked && microtime(true) < $until);
    if (! $blocked) {
        exit(4);
    }
}
$request = Request::create("/api/v1/workspaces/{$id}", 'DELETE', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
], json_encode($body, JSON_THROW_ON_ERROR));
$response = $app->make(HttpKernel::class)->handle($request);
if ($worker !== null) {
    DB::commit();
}
echo $response->getStatusCode()."\n";
