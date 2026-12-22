<?php

namespace App\Console\Commands;

use App\Console\WorkspaceCommand;
use App\Embedding\EmbeddingQueue;
use App\Models\Comment;
use App\Models\Segment;
use App\Segmentation\SegmentWriter;
use Illuminate\Support\Facades\DB;

/**
 * Stores the segments of the comments of one workspace that have none: comments stored before
 * the masking stage stored segments. A batch at a time, each in its own transaction, by
 * ascending id. A comment that another run of this command has locked is left to that run, and
 * one whose segments are found once it is locked is left as it is, so two runs at once write
 * each segment once. It prints counts, never text, and then queues the workspace's embedding.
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
        $after = 0;
        $comments = 0;
        $segments = 0;

        while (true) {
            $done = DB::transaction(function () use ($writer, $after, $batch): ?array {
                // No key update, so the embedding stage's writes, which only share the key, never make a comment skipped.
                $picked = Comment::query()->where('id', '>', $after)->where('masked_text', '!=', '')->whereDoesntHave('segments')
                    ->orderBy('id')->limit((int) $batch)->lock('for no key update skip locked')
                    ->get(['id', 'masked_text', 'language']);

                if ($picked->isEmpty()) {
                    return null;
                }

                // Read again under the lock: a run that committed after this statement began wrote them.
                $segmented = Segment::query()->whereIn('comment_id', $picked->modelKeys())->distinct()->pluck('comment_id')->map(fn (mixed $id): int => (int) $id)->all();
                $cut = 0;
                $written = 0;

                foreach ($picked as $comment) {
                    if (! in_array($comment->id, $segmented, true)) {
                        $written += $writer->write($comment);
                        $cut++;
                    }
                }

                return [$picked->last()->id, $cut, $written];
            });

            if ($done === null) {
                break;
            }

            [$after, $inBatch, $segmentsInBatch] = $done;
            $comments += $inBatch;
            $segments += $segmentsInBatch;
        }

        $this->line(sprintf('comments segmented: %d', $comments));
        $this->line(sprintf('segments stored: %d', $segments));
        // Comments another run held, or being deleted, at the moment of the pick: a later run takes them.
        $left = Comment::query()->where('masked_text', '!=', '')->whereDoesntHave('segments')->count();
        $this->line(sprintf('comments still without segments: %d', $left));

        if ($segments > 0) {
            $this->line(EmbeddingQueue::dispatch($workspaceId) ? 'embedding: queued' : 'embedding: already queued');
        }

        return self::SUCCESS;
    }
}
