<?php

/*
 * A second process for MaskingLeaseTest: one masking run taking an import's lease through the
 * application, in a transaction of its own. Arguments: workspace id, import id, and the two keys
 * of a session advisory lock the test holds. It reads its settings as the tests do and refuses,
 * printing `wrong-database`, unless its database is named *_test and shows that lock held by
 * another session: only the test's own live database can. Otherwise it prints `begun` once its
 * transaction is open, then `taken` or `refused`, or `failed` and the error's class.
 */

use App\Masking\MaskingLease;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();

[, $workspace, $import, $high, $low] = array_map(intval(...), array_pad(array_slice($argv, 0, 5), 5, '0'));

$step = function (string $word): void {
    echo $word, PHP_EOL;
    flush();
};

try {
    $server = TestCase::serverOf($app);
    // The two-key form shows its keys as classid and objid, with objsubid 2.
    $held = DB::scalar("select exists (select 1 from pg_locks where locktype = 'advisory' and granted and pid <> pg_backend_pid() and database = (select oid from pg_database where datname = current_database()) and classid = ?::oid and objid = ?::oid and objsubid = 2)", [$high, $low]);

    // Before any write: a test database, and the one whose session holds the test's lock.
    if ($held !== true || ! str_ends_with($server['name'], '_test')) {
        $step('wrong-database');
        exit(2);
    }

    $token = $app->make(WorkspaceContext::class)->run($workspace, fn (): ?string => DB::transaction(function () use ($app, $import, $step): ?string {
        // A first statement, so the transaction is open in the database before the lease is tried.
        DB::select('select 1');
        $step('begun');

        return $app->make(MaskingLease::class)->take($import);
    }));

    $step($token === null ? 'refused' : 'taken');
} catch (Throwable $e) {
    // The class only: a message could hold values.
    $step('failed '.$e::class);
    exit(1);
}
