<?php

use App\Imports\SourceDeletion;
use App\Models\Source;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Illuminate\Contracts\Console\Kernel;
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

[, $workspace, $source, $waitFor, $holdMs] = $argv;
app(WorkspaceContext::class)->set((int) $workspace);
echo DB::scalar('select pg_backend_pid()')."\n";
if (trim((string) fgets(STDIN)) !== 'delete') {
    exit(3);
}

DB::transaction(function () use ($source, $waitFor, $holdMs) {
    app(WorkspaceLocks::class)->workspace();
    app(SourceDeletion::class)->delete(Source::query()->lockForUpdate()->findOrFail((int) $source), null);
    if ((int) $waitFor !== 0) {
        echo "deleted\n";
        $until = microtime(true) + 3;
        do {
            $waiting = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [(int) $waitFor]);
        } while (! $waiting && microtime(true) < $until);
        // Keep the lock beyond the search budget, starting only once the recorder is waiting.
        usleep((int) $holdMs * 1000);
        echo $waiting ? "blocked\n" : "no wait\n";
    }
});
echo "committed\n";
