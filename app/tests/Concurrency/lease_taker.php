<?php

/*
 * A second process for MaskingLeaseTest: one masking run taking an import's lease through the
 * application, in a transaction of its own. Arguments: workspace id, import id, and the database
 * name, host and port the test runs against. It reads its settings as the tests do and refuses,
 * printing `wrong-database`, unless it lands in that same database, named *_test. Otherwise it
 * prints `begun` once its transaction is open, then `taken` or `refused`, or `failed` and the
 * error's class.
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

[, $workspace, $import] = array_map(intval(...), array_slice($argv, 0, 3));
$expected = ['name' => (string) ($argv[3] ?? ''), 'host' => (string) ($argv[4] ?? ''), 'port' => (int) ($argv[5] ?? 0)];

$step = function (string $word): void {
    echo $word, PHP_EOL;
    flush();
};

try {
    $server = TestCase::serverOf($app);

    // Before any write: the same database as the test's, by what the server says, and a test one.
    if ($server !== $expected || ! str_ends_with($server['name'], '_test')) {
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
