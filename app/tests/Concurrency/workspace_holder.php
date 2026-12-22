<?php

/*
 * A second process for SegmentBackfillTest: holds one workspace's row, as the other writers take
 * it, until a third connection sees another session wait on this one, then commits. Argument:
 * the workspace id. It reads its settings as the tests do and refuses, printing
 * `wrong-database`, unless its database is named *_test, and `wrong-row` unless it locked the
 * row it asked for. Otherwise it prints `held`, then `blocked` and the waiting session's process
 * id, or `not-blocked` once three seconds have passed, then `committed`; or `failed` and the
 * error's class.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();

$workspace = (int) ($argv[1] ?? 0);

$step = function (string $word): void {
    echo $word, PHP_EOL;
    flush();
};

try {
    if (! str_ends_with(TestCase::serverOf($app)['name'], '_test')) {
        $step('wrong-database');
        exit(2);
    }

    // The watching connection is the app's in all but name, with waits of its own.
    config(['database.connections.watch' => config('database.connections.pgsql')]);
    $watch = DB::connection('watch');
    $watch->statement("set lock_timeout = '400ms'");
    $watch->statement("set statement_timeout = '2s'");
    DB::statement("set lock_timeout = '400ms'");

    DB::select("select set_config('app.workspace_id', ?, false)", [(string) $workspace]);
    DB::beginTransaction();
    $locked = array_map(intval(...), array_column(DB::select('select id from workspaces where id = ? for update', [$workspace]), 'id'));

    if ($locked !== [$workspace]) {
        DB::rollBack();
        $step('wrong-row');
        exit(3);
    }

    $step('held');
    $mine = (int) DB::scalar('select pg_backend_pid()');
    $blocked = null;
    $until = microtime(true) + 3;

    while ($blocked === null && microtime(true) < $until) {
        $blocked = $watch->scalar('select pid from pg_stat_activity where ? = any(pg_blocking_pids(pid)) order by pid limit 1', [$mine]);

        if ($blocked === null) {
            usleep(20000);
        }
    }

    DB::commit();
    $step($blocked === null ? 'not-blocked' : "blocked {$blocked}");
    $step('committed');
} catch (Throwable $e) {
    $step('failed '.$e::class);
    exit(1);
}
