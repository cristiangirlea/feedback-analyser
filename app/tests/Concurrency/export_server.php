<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/server.php';

$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();
$name = DB::getDefaultConnection();
config(["database.connections.{$name}" => concurrencyConnection()]);
config(['limits.exports.idle_seconds' => (int) getenv('EXPORT_IDLE_SECONDS')]);
DB::purge($name);
$pdo = DB::connection()->getPdo();
if (concurrencyMismatch($pdo) !== null || ! str_ends_with(concurrencyServerOf($pdo)['database'], '_test')) {
    exit(2);
}

$interrupted = false;
Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$interrupted) {
    if ($event->message === 'workspace.export_interrupted') {
        $interrupted = true;
    }
});
DB::listen(function (QueryExecuted $query) {
    if (str_contains($query->sql, 'from "sources"')) {
        // The client has the first file. Wait until the test has done its part.
        fgets(fopen('php://stdin', 'r'));
    }
});
$app->make(HttpKernel::class)->handle(Request::capture())->sendContent();
$outcome = match (true) {
    ! $interrupted || DB::transactionLevel() !== 0 => 'unexpected',
    (bool) connection_aborted() => 'released',
    default => 'broken off',
};
file_put_contents('php://stdout', $outcome."\n");
