<?php

namespace App\Http\Controllers;

use App\Support\BootChecks;
use App\Support\DatabaseRateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class HealthController extends Controller
{
    // The process answers; nothing else is checked, so a restart is not triggered by the database.
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    // Ready means the database answers, the application key is usable and the rate limits can be counted. The reason for a failure goes to the log, not the body.
    public function ready(DatabaseRateLimiter $limiter): JsonResponse
    {
        try {
            DB::select('select 1');
            BootChecks::requireApplicationKey(Config::get('app.key'), Config::string('app.cipher'));

            if (! $limiter->ready()) {
                throw new RuntimeException('The rate_limits table is missing, or the connection\'s role cannot write it; run the migrations.');
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'unavailable'], 503);
        }

        return response()->json(['status' => 'ok']);
    }
}
