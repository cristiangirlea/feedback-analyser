<?php

namespace App\Sentiment;

use App\Embedding\PendingTexts;
use App\Models\Comment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;

/** @phpstan-import-type Pending from PendingTexts */
final class SentimentTexts extends PendingTexts
{
    protected const string RELATION = 'sentiments';

    /** @return list<Pending> */
    public function next(?int $modelId, int $limit): array
    {
        $chars = Config::integer('sentiment.text_chars');
        $pending = [];

        $comments = $this->comments($modelId, 0)
            ->whereRaw('char_length(masked_text) <= ?', [$chars])
            ->limit($limit)->get(['id', 'masked_text']);

        foreach ($comments as $comment) {
            $pending[] = ['kind' => self::COMMENT, 'id' => $comment->id, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => $comment->masked_text];
        }

        if (count($pending) === $limit) {
            return $pending;
        }

        $segments = $this->segments($modelId, 0)->limit($limit - count($pending))->get(['id', 'masked_text']);

        foreach ($segments as $segment) {
            $pending[] = ['kind' => self::SEGMENT, 'id' => $segment->id, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => mb_substr($segment->masked_text, 0, $chars, 'UTF-8')];
        }

        return $pending;
    }

    /** @return Builder<Comment> */
    public function ready(int $modelId): Builder
    {
        return $this->comments($modelId, 0)
            ->whereRaw('char_length(masked_text) > ?', [Config::integer('sentiment.text_chars')])
            ->whereHas('segments')
            ->whereDoesntHave('segments', fn (Builder $segments) => $segments->whereDoesntHave('sentiments', fn (Builder $labels) => $labels->where('model_id', $modelId)));
    }

    public function complete(int $modelId): bool
    {
        return ! $this->comments($modelId, 0)->exists() && ! $this->segments($modelId, 0)->exists();
    }
}
