<?php

namespace App\Segmentation;

use App\Models\Comment;
use App\Models\Segment as StoredSegment;
use RuntimeException;

/**
 * Stores a comment's segments: its masked text cut by the segmenter in the comment's language,
 * through the model, a bounded number of rows to an insert, since a comment of many short
 * clauses has thousands and the caller holds the workspace's lock meanwhile. It opens no
 * transaction: the caller's holds the comment too, so a comment is never kept without its
 * segments. A failure is the segmenter's or the database's, passed on as it is.
 */
final readonly class SegmentWriter
{
    // Six bound values a row: far below PostgreSQL's limit on one statement's parameters.
    public const int ROWS_PER_INSERT = 500;

    public function __construct(private Segmenter $segmenter) {}

    /**
     * @return int the segments written
     *
     * @throws RuntimeException when the text cannot be read; its message holds nothing of the text
     */
    public function write(Comment $comment): int
    {
        return $this->store($comment, $this->cut($comment));
    }

    /**
     * The comment's segments, not yet stored.
     *
     * @return list<Segment>
     *
     * @throws RuntimeException when the text cannot be read; its message holds nothing of the text
     */
    public function cut(Comment $comment): array
    {
        return $this->segmenter->segment($comment->masked_text, $comment->language);
    }

    /**
     * @param  list<Segment>  $segments  the comment's own, from cut()
     * @return int the segments written
     */
    public function store(Comment $comment, array $segments): int
    {
        $written = 0;

        foreach (array_chunk($segments, self::ROWS_PER_INSERT) as $chunk) {
            $written += StoredSegment::insertNew(array_map(fn (Segment $segment): StoredSegment => new StoredSegment([
                'comment_id' => $comment->id,
                'ordinal' => $segment->ordinal,
                'start_offset' => $segment->start,
                'end_offset' => $segment->end,
                'masked_text' => $segment->text,
            ]), $chunk));
        }

        return $written;
    }
}
