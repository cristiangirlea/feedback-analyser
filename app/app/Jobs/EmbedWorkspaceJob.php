<?php

namespace App\Jobs;

use App\Embedding\EmbeddingProcessor;
use App\Sentiment\SentimentResume;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;

final class EmbedWorkspaceJob extends TextWorkspaceJob
{
    public function handle(EmbeddingProcessor $processor): void
    {
        // One dispatch at commit covers both stages, even when embedding has to pause.
        if ($this->workspaceId !== null && $this->job !== null && ! $this->job instanceof SyncJob && Config::string('sentiment.model_manifest_dir') !== '') {
            app(SentimentResume::class)->consider($this->workspaceId);
        }

        $this->process($processor);
    }
}
