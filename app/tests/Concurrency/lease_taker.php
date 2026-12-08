<?php

/*
 * A second process for MaskingLeaseTest: one masking run taking an import's lease through the
 * application, in a transaction of its own. Arguments: workspace id, import id. It prints
 * `begun` once its transaction is open, then `taken` or `refused`, or `failed` and the error's class.
 */

use App\Masking\MaskingLease;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $workspace, $import] = array_map(intval(...), $argv);

$step = function (string $word): void {
    echo $word, PHP_EOL;
    flush();
};

try {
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
