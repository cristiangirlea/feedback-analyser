<?php

namespace App\Console\Commands;

use App\Console\WorkspaceCommand;
use App\Embedding\EmbeddingQueue;
use App\Models\Comment;
use App\Segmentation\SegmentWriter;
use App\Support\WorkspaceLocks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores the segments of the comments of one workspace that have none: comments stored before
 * the masking stage stored segments. A batch at a time, by ascending id, each in its own
 * transaction that takes the workspace's row first, as every writer of comments, segments and
 * vectors does: so it never holds a lock another writer waits on while it waits for one. The
 * batch is read again under that lock, so a comment segmented or deleted meanwhile is left
 * alone and two runs at once write each segment once. It prints counts, never text; a failure
 * is reported to the log through the app's redaction and named on the terminal without detail.
 */
final class BackfillSegmentsCommand extends WorkspaceCommand
{
    protected $signature = 'segments:backfill {--batch=200 : Comments to a transaction, 1 to 1000}';

    protected $description = 'Store the segments of the workspace\'s comments that have none, then queue their embedding';

    protected function handleInWorkspace(int $workspaceId): int
    {
        $batch = $this->option('batch');
        $batch = is_scalar($batch) ? (string) $batch : '';

        if (preg_match('/\A[1-9][0-9]{0,3}\z/', $batch) !== 1 || (int) $batch > 1000) {
            $this->error('Give --batch as a whole number from 1 to 1000.');

            return self::INVALID;
        }

        $writer = app(SegmentWriter::class);
        $locks = app(WorkspaceLocks::class);
        $after = 0;
        $comments = 0;
        $segments = 0;

        try {
            while (true) {
                // Read without a lock, only to learn which comments to take; they are read again under the workspace's.
                $ids = self::unsegmented()->where('id', '>', $after)->orderBy('id')->limit((int) $batch)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

                if ($ids === []) {
                    break;
                }

                [$cut, $written] = DB::transaction(function () use ($writer, $locks, $ids): array {
                    $locks->workspace();
                    $cut = 0;
                    $written = 0;

                    // Under the lock: a comment another run segmented, or one deleted with its source, since the read above is gone from here.
                    foreach (self::unsegmented()->whereIn('id', $ids)->orderBy('id')->get(['id', 'masked_text', 'language']) as $comment) {
                        $written += $writer->write($comment);
                        $cut++;
                    }

                    return [$cut, $written];
                });

                $after = $ids[count($ids) - 1];
                $comments += $cut;
                $segments += $written;
            }
        } catch (Throwable $e) {
            // The exception's own message can hold a segment's text: the log gets the redacted record, the terminal none of it.
            report($e);
            $this->error(sprintf('The backfill stopped on an error after %d comments; the batch it was in stored nothing. The log has the error.', $comments));

            return self::FAILURE;
        }

        $this->line(sprintf('comments segmented: %d', $comments));
        $this->line(sprintf('segments stored: %d', $segments));

        try {
            // Comments stored without segments after this run passed their place: a later run takes them.
            $this->line(sprintf('comments still without segments: %d', self::unsegmented()->count()));

            if ($segments > 0) {
                $this->line(EmbeddingQueue::dispatch($workspaceId) ? 'embedding: queued' : 'embedding: already queued');
            }
        } catch (Throwable $e) {
            // The segments have committed; only the count or the queueing failed. Same redaction as above.
            report($e);
            $this->error('The segments above are stored, but an error followed and the embedding may not be queued. The log has the error; `php artisan embeddings:resume` queues it.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return Builder<Comment>
     */
    private static function unsegmented(): Builder
    {
        return Comment::query()->where('masked_text', '!=', '')->whereDoesntHave('segments');
    }
}
