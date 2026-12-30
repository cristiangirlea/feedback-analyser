<?php

namespace App\Sentiment;

use App\Embedding\EmbeddingResume;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

final class SentimentResume extends EmbeddingResume
{
    public function __construct(private readonly SentimentTexts $texts, WorkspaceContext $context)
    {
        parent::__construct($texts, $context);
    }

    public function consider(int $workspaceId): bool
    {
        $workspace = SentimentLease::free(Workspace::query()->whereKey($workspaceId))->first(['id', 'sentiment_model_id']);

        if ($workspace === null) {
            return false;
        }

        $model = $workspace->sentiment_model_id;
        $pending = $this->texts->next($model, 1) !== [] || ($model !== null && $this->texts->ready($model)->exists());

        return $pending && SentimentQueue::dispatch($workspaceId);
    }
}
