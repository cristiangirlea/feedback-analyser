<?php

namespace App\Embedding;

use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues the embedding of every workspace with a text that has no vector under its model, or old
 * vectors left after a rebuild's switch, that no run works on and that is not paused. A workspace
 * whose job still waits is not queued twice (EmbeddingQueue). This picks up comments stored before
 * an upgrade, segments, a lost dispatch, the synchronous queue and the end of a pause that needed
 * a maintainer.
 */
final class EmbeddingResume
{
    // How often the schedule runs it, in minutes.
    public const int MINUTES = 5;

    private int $failures = 0;

    public function __construct(private readonly PendingTexts $pending, private readonly WorkspaceContext $context) {}

    // How many workspaces had their embedding queued.
    public function resume(): int
    {
        $resumed = 0;
        $this->failures = 0;

        // Ids only, through the one database function that lists them; each is read inside itself.
        foreach (DB::select('select id from app_workspace_ids() as listed(id)') as $listed) {
            $workspaceId = (int) $listed->id;

            try {
                $resumed += $this->context->run($workspaceId, fn (): bool => $this->consider($workspaceId)) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failures++;
                report($e);
            }
        }

        return $resumed;
    }

    public function failures(): int
    {
        return $this->failures;
    }

    private function consider(int $workspaceId): bool
    {
        $workspace = EmbeddingLease::free(Workspace::query()->whereKey($workspaceId))->first(['id', 'embedding_model_id', 'embed_cleanup_pending']);

        if ($workspace === null || (! $workspace->embed_cleanup_pending && $this->pending->next($workspace->embedding_model_id, 1) === [])) {
            return false;
        }

        return EmbeddingQueue::dispatch($workspaceId);
    }
}
