<?php

namespace App\Sentiment;

use App\Bridge\BridgeCalls;
use App\Embedding\PendingTexts;
use App\Models\Comment;
use App\Models\Segment;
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

        $comments = $this->unlabelledComments($modelId)
            ->whereRaw('char_length(masked_text) <= ?', [$chars])
            ->limit($limit)->get(['id', 'masked_text']);

        foreach ($comments as $comment) {
            $pending[] = ['kind' => self::COMMENT, 'id' => $comment->id, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => $comment->masked_text];
        }

        if (count($pending) === $limit) {
            return $pending;
        }

        $segments = $this->classifiable($this->segments($modelId, 0))->limit($limit - count($pending))->get(['id', 'masked_text']);

        foreach ($segments as $segment) {
            $pending[] = ['kind' => self::SEGMENT, 'id' => $segment->id, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => mb_substr($segment->masked_text, 0, $chars, 'UTF-8')];
        }

        return $pending;
    }

    public function hasWork(?int $modelId): bool
    {
        return parent::hasWork($modelId) || ($modelId !== null && $this->ready($modelId)->exists());
    }

    /** @return Builder<Comment> */
    public function ready(int $modelId): Builder
    {
        return $this->unlabelledComments($modelId)
            ->whereRaw('char_length(masked_text) > ?', [Config::integer('sentiment.text_chars')])
            ->whereHas('segments', fn (Builder $segments) => $this->classifiable($segments))
            ->whereDoesntHave('segments', fn (Builder $segments) => $this->classifiable($segments)
                ->whereDoesntHave('sentiments', fn (Builder $labels) => $labels->where('model_id', $modelId)));
    }

    public function complete(int $modelId): bool
    {
        return ! $this->unlabelledComments($modelId)
            ->where(fn (Builder $comments) => $comments->whereDoesntHave('segments')
                ->orWhereHas('segments', fn (Builder $segments) => $this->classifiable($segments))
                ->orWhereRaw('char_length(masked_text) <= ?', [Config::integer('sentiment.text_chars')]))
            ->exists() && ! $this->classifiable($this->segments($modelId, 0))->exists();
    }

    /** @return Builder<Comment> */
    private function unlabelledComments(?int $modelId): Builder
    {
        return $this->comments($modelId, 0)->whereRaw("translate(masked_text, ?, '') <> ''", [BridgeCalls::WHITESPACE]);
    }

    /** @return Builder<Segment> */
    public function classifiableSegments(): Builder
    {
        return $this->classifiable(Segment::query());
    }

    /**
     * @param  Builder<Segment>  $segments
     * @return Builder<Segment>
     */
    private function classifiable(Builder $segments): Builder
    {
        return $segments->whereRaw("translate(left(masked_text, ?), ?, '') <> ''", [Config::integer('sentiment.text_chars'), BridgeCalls::WHITESPACE]);
    }
}
