<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthController extends Controller
{
    // The process answers; nothing else is checked, so a restart is not triggered by the database.
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    // Ready means the database answers. The reason for a failure goes to the log, not the body.
    public function ready(): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'unavailable'], 503);
        }

        return response()->json(['status' => 'ok']);
    }
}
