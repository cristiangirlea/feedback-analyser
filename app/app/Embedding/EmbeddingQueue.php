<?php

namespace App\Embedding;

use App\Jobs\EmbedWorkspaceJob;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Queues the embedding of a workspace once a comment of it is stored, when the transaction that
 * stored it commits. The job is unique per workspace while it waits, so a run of stored comments
 * queues one. On the synchronous queue the job would run inside the run that stored the comment,
 * so there the scheduled resume queues it instead.
 */
final class EmbeddingQueue
{
    public static function afterStore(int $workspaceId): void
    {
        if (Config::get('queue.default') === 'sync') {
            return;
        }

        // The commit may come after the code that stored the comment has left its workspace.
        DB::afterCommit(fn () => app(WorkspaceContext::class)->run($workspaceId, function () use ($workspaceId): void {
            EmbedWorkspaceJob::dispatch($workspaceId);
        }));
    }
}
