<?php

use App\Jobs\TrendWorkspaceJob;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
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
CarbonImmutable::setTestNow('2027-02-10 12:00:00 UTC');
$id = (int) $argv[1];
echo "ready\n";
if (fgets(STDIN) === false) {
    exit(1);
}
$app->make(WorkspaceContext::class)->run($id, fn () => (new TrendWorkspaceJob($id))->handle());
echo "done\n";
