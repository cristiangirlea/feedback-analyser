<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Support\Audit;
use App\Workspaces\ExportSlot;
use App\Workspaces\WorkspaceExport;
use App\Workspaces\ZipStream;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WorkspaceExportController extends Controller
{
    public function __invoke(Request $request, ExportSlot $slots): Response
    {
        $workspace = $this->currentWorkspace();
        Gate::authorize('export', $workspace);
        $token = $this->token($request);
        $user = $this->user($request);
        $id = $workspace->id;
        $headers = [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="workspace-'.$id.'-'.now('UTC')->toDateString().'.zip"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, no-cache, max-age=0',
        ];
        if ($request->isMethod('HEAD')) {
            return response('', 200, $headers);
        }

        // Held across the audit commit and the deferred response, and an erase is refused until it ends.
        $slot = $slots->take($id);
        try {
            DB::transaction(function () use ($request, $user, $id): void {
                $this->lockForWrite($request);
                Gate::authorize('export', $this->currentWorkspace());
                Audit::record('workspace.export_started', 'workspace', $id, $user->id);
            });

            return response()->stream(function () use ($slot, $id, $user, $token): void {
                $previous = ignore_user_abort(true);
                $limit = (int) ini_get('max_execution_time');
                $seconds = Config::integer('limits.exports.seconds');
                // The deadline below ends the export. PHP's own limit would append an error to the ZIP.
                set_time_limit($seconds * 2);
                try {
                    ExportSlot::renew($slot);
                    // Authentication middleware has already cleared the workspace when the stream starts.
                    $zip = new ZipStream(hrtime(true) + $seconds * 1_000_000_000);
                    $this->context()->run($id, fn () => $this->snapshot(function () use ($zip, $user, $token): void {
                        // A reader that stalls blocks PHP, so the database itself has to end the snapshot.
                        DB::select("select set_config('idle_in_transaction_session_timeout', ?, true), set_config('statement_timeout', ?, true)", [
                            Config::integer('limits.exports.idle_seconds').'s', Config::integer('limits.exports.query_seconds').'s',
                        ], false);
                        Gate::forUser($user)->authorize('export', $this->currentWorkspace());
                        abort_unless(ApiToken::query()->where('can_write', true)->find($token->id)?->isUsable(), 403);
                        WorkspaceExport::write($zip);
                    }));
                    // Only a committed snapshot gets the directory that makes a complete ZIP.
                    $zip->finish();
                } catch (Throwable $failure) {
                    Log::warning('workspace.export_interrupted', ['workspace_id' => $id, 'exception' => $failure::class]);
                } finally {
                    $slot->disconnect();
                    ignore_user_abort((bool) $previous);
                    set_time_limit($limit);
                }
            }, 200, $headers);
        } catch (Throwable $failure) {
            $slot->disconnect();
            throw $failure;
        }
    }
}
