<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * For joins over whole themes or sources. A vacuum beside a large open transaction records full
 * tables as empty; the planner then joins them with nested loops that read a table once per row.
 */
final class NestedLoops
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function without(Closure $callback): mixed
    {
        // A failure rolls the setting back with the transaction.
        return DB::transaction(function () use ($callback): mixed {
            $before = DB::scalar("select current_setting('enable_nestloop')");
            DB::select("select set_config('enable_nestloop', 'off', true)");
            $result = $callback();
            DB::select("select set_config('enable_nestloop', ?, true)", [$before]);

            return $result;
        });
    }
}
