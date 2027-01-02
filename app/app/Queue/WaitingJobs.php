<?php

namespace App\Queue;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

// Whether the database queue still holds a job, waiting or taken by a worker: what a unique lock or a mark that has run out no longer says.
final class WaitingJobs
{
    /**
     * @param  class-string  $job
     * @param  string  $key  the payload key the id travels under
     */
    public static function has(string $job, string $key, int $id): bool
    {
        $connection = Config::string('queue.default');

        // The synchronous queue holds none.
        if (Config::get("queue.connections.{$connection}.driver") !== 'database') {
            return false;
        }

        return DB::connection(Config::get("queue.connections.{$connection}.connection"))
            ->table(Config::string("queue.connections.{$connection}.table"))
            ->where('queue', Config::string("queue.connections.{$connection}.queue"))
            ->whereRaw("payload::jsonb ->> 'displayName' = ?", [$job])
            ->whereRaw('payload::jsonb ->> ? = ?', [$key, (string) $id])
            ->exists();
    }
}
