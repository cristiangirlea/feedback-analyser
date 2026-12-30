<?php

namespace App\Embedding;

use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\WorkspaceJob;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues the embedding of a workspace, at most one job waiting per workspace. The workspace
 * keeps a mark (`embed_queued_until`) from the dispatch until the job starts; while it holds,
 * nothing queues another. Once it has run out, another is queued only if the queue holds none
 * for the workspace: stopped workers leave the one job waiting, a flushed queue loses it.
 */
class EmbeddingQueue
{
    protected const string MARK = 'embed_queued_until';

    protected const string JOB = EmbedWorkspaceJob::class;

    /**
     * Once a comment is stored, when the transaction that stored it commits. On the synchronous
     * queue the job would run inside the run that stored the comment, so there the scheduled
     * resume queues it instead.
     */
    public static function afterStore(int $workspaceId): void
    {
        if (Config::get('queue.default') === 'sync') {
            return;
        }

        // The commit may come after the code that stored the comment has left its workspace.
        DB::afterCommit(fn () => app(WorkspaceContext::class)->run($workspaceId, function () use ($workspaceId): void {
            static::dispatch($workspaceId);
        }));
    }

    // Whether a job was queued: none while one waits for the workspace. In the workspace's context.
    public static function dispatch(int $workspaceId, int $delay = 0): bool
    {
        $mark = Workspace::query()->whereKey($workspaceId)->value(static::MARK);

        if (is_string($mark) && (Carbon::parse($mark, 'UTC')->gt(now()->utc()) || self::waiting($workspaceId))) {
            return false;
        }

        $job = new (static::JOB)($workspaceId);

        if ($delay > 0) {
            $job->delay($delay);
        }

        $until = now()->utc()->addSeconds($job->uniqueFor())->format('Y-m-d H:i:s');
        // Set before the dispatch, so a job the synchronous queue runs at once clears it; of two callers, one sets it.
        $claimed = Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)
            ->where(fn ($query) => is_string($mark) ? $query->where(static::MARK, $mark) : $query->whereNull(static::MARK))
            ->update([static::MARK => $until]));

        if ($claimed !== 1) {
            return false;
        }

        try {
            dispatch($job);
        } catch (Throwable $e) {
            // Nothing was queued, so nothing may hold the mark; the framework releases the unique lock.
            Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->where(static::MARK, $until)->update([static::MARK => null]));

            throw $e;
        }

        return true;
    }

    // A job of the workspace has started: the next dispatch may queue one.
    public static function started(int $workspaceId): void
    {
        Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->whereNotNull(static::MARK)->update([static::MARK => null]));
    }

    // Whether the database queue holds an embedding job of the workspace; the synchronous queue holds none.
    private static function waiting(int $workspaceId): bool
    {
        $connection = Config::string('queue.default');

        if (Config::get("queue.connections.{$connection}.driver") !== 'database') {
            return false;
        }

        return DB::connection(Config::get("queue.connections.{$connection}.connection"))
            ->table(Config::string("queue.connections.{$connection}.table"))
            ->where('queue', Config::string("queue.connections.{$connection}.queue"))
            ->whereRaw("payload::jsonb ->> 'displayName' = ?", [static::JOB])
            ->whereRaw('payload::jsonb ->> ? = ?', [WorkspaceJob::PAYLOAD_KEY, (string) $workspaceId])
            ->exists();
    }
}
