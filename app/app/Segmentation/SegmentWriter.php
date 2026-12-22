<?php

namespace App\Segmentation;

use App\Models\Comment;
use App\Models\Segment as StoredSegment;
use RuntimeException;

/**
 * Stores a comment's segments: its masked text cut by the segmenter in the comment's language,
 * one row each, through the model. It opens no transaction: the caller's holds the comment too,
 * so a comment is never kept without its segments. A failure is the segmenter's or the
 * database's, passed on as it is.
 */
final readonly class SegmentWriter
{
    public function __construct(private Segmenter $segmenter) {}

    /**
     * @return int the segments written
     *
     * @throws RuntimeException when the text cannot be read; its message holds nothing of the text
     */
    public function write(Comment $comment): int
    {
        $segments = $this->segmenter->segment($comment->masked_text, $comment->language);

        foreach ($segments as $segment) {
            StoredSegment::query()->create([
                'comment_id' => $comment->id,
                'ordinal' => $segment->ordinal,
                'start_offset' => $segment->start,
                'end_offset' => $segment->end,
                'masked_text' => $segment->text,
            ]);
        }

        return count($segments);
    }
}
