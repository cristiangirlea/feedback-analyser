<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\SentenceSplitter;
use App\Masking\UnsplittableText;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use PhpAiBridge\Client;

/**
 * The masked texts of the current workspace that have no vector under a model yet, read from
 * `comments.masked_text` and `segments.masked_text` and nowhere else. A comment counts as done
 * once its window 0 has a vector: the store writes window 0 only beside every other window of
 * the comment, so a comment cut short between two batches is taken up again. Text of white
 * space alone has nothing to embed and is passed over. Only windows cut with the current size
 * count: a set left part-way under another size is cut again whole.
 *
 * @phpstan-type Pending array{kind: string, id: int, ordinal: int, windows: int, chars: int|null, text: string}
 */
class PendingTexts
{
    public const string COMMENT = 'comment';

    public const string SEGMENT = 'segment';

    // Rows read in one query while looking for pending texts.
    protected const string RELATION = 'embeddings';

    protected const int CHUNK = 200;

    /**
     * Up to the limit of texts, the comments' windows first, a comment's other windows before its window 0.
     *
     * @param  int|null  $modelId  null when no model is known yet: every text is pending
     * @return list<Pending>
     */
    public function next(?int $modelId, int $limit): array
    {
        $pending = [];
        $chars = max(1, Config::integer('embedding.window_chars'));
        $windows = new Windows($chars);
        $after = 0;

        while (count($pending) < $limit) {
            $comments = $this->comments($modelId, $after)
                ->limit(self::CHUNK)->get(['id', 'masked_text']);

            if ($comments->isEmpty()) {
                break;
            }

            $after = (int) $comments->last()->id;
            $stored = $modelId === null ? collect() : Embedding::query()->where('model_id', $modelId)->whereIn('comment_id', $comments->pluck('id'))
                ->where('window_chars', $chars)->get(['comment_id', 'window_ordinal'])->groupBy('comment_id');

            foreach ($comments as $comment) {
                $texts = $windows->of($comment->masked_text);
                $have = $stored->get($comment->id)?->pluck('window_ordinal')->all() ?? [];
                // Window 0 last: its vector says the comment is done.
                $ordinals = [...array_slice(array_keys($texts), 1), ...($texts === [] ? [] : [0])];

                foreach ($ordinals as $ordinal) {
                    if (count($pending) >= $limit) {
                        break 2;
                    }

                    if (! in_array($ordinal, $have, true)) {
                        $pending[] = ['kind' => self::COMMENT, 'id' => $comment->id, 'ordinal' => $ordinal, 'windows' => count($texts), 'chars' => $chars, 'text' => $texts[$ordinal]];
                    }
                }
            }
        }

        $after = 0;

        while (count($pending) < $limit) {
            $segments = $this->segments($modelId, $after)
                ->limit(self::CHUNK)->get(['id', 'masked_text']);

            if ($segments->isEmpty()) {
                break;
            }

            $after = (int) $segments->last()->id;

            foreach ($segments as $segment) {
                $text = self::segmentText($segment->masked_text);

                if ($text !== null) {
                    $pending[] = ['kind' => self::SEGMENT, 'id' => $segment->id, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => $text];
                }

                if (count($pending) >= $limit) {
                    break 2;
                }
            }
        }

        return $pending;
    }

    public function hasWork(?int $modelId): bool
    {
        return $this->next($modelId, 1) !== [];
    }

    /** @return Builder<Comment> */
    protected function comments(?int $modelId, int $after): Builder
    {
        return Comment::query()
            ->when($modelId !== null, fn (Builder $query) => $query->whereDoesntHave(static::RELATION, fn (Builder $rows) => $rows->where('model_id', $modelId)->when(static::RELATION === 'embeddings', fn (Builder $query) => $query->where('window_ordinal', 0))))
            ->where('id', '>', $after)->orderBy('id');
    }

    /** @return Builder<Segment> */
    protected function segments(?int $modelId, int $after): Builder
    {
        return Segment::query()
            ->when($modelId !== null, fn (Builder $query) => $query->whereDoesntHave(static::RELATION, fn (Builder $rows) => $rows->where('model_id', $modelId)))
            ->where('id', '>', $after)->orderBy('id');
    }

    // The model reads a segment's start only; one longer than the bridge takes is sent as its first piece.
    private static function segmentText(string $text): ?string
    {
        if (BridgeCalls::blank($text)) {
            return null;
        }

        if (mb_strlen($text, 'UTF-8') <= Client::MAX_TEXT_CHARACTERS) {
            return $text;
        }

        try {
            return (new SentenceSplitter(Client::MAX_TEXT_CHARACTERS))->split($text)[0][1];
        } catch (UnsplittableText) {
            return null;
        }
    }
}
