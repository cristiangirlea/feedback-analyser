<?php

use App\Support\NestedLoops;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Here no test transaction surrounds the call, as in a job.
it('turns nested loops off for one call and back on after it, also when it fails', function () {
    $current = fn (): string => DB::scalar("select current_setting('enable_nestloop')");

    expect(DB::transactionLevel())->toBe(0)
        ->and($current())->toBe('on')
        ->and(NestedLoops::without($current))->toBe('off')
        ->and($current())->toBe('on')
        ->and(fn () => NestedLoops::without(fn () => DB::select('select 1/0')))->toThrow(QueryException::class, 'division by zero')
        ->and($current())->toBe('on')
        ->and(DB::transactionLevel())->toBe(0);
});
