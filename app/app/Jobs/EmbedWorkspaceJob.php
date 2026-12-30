<?php

namespace App\Jobs;

use App\Embedding\EmbeddingProcessor;
use App\Sentiment\SentimentQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

final class EmbedWorkspaceJob extends TextWorkspaceJob
{
    public function handle(EmbeddingProcessor $processor): void
    {
        // One dispatch at commit covers both stages, even when embedding has to pause.
        if ($this->workspaceId !== null && $this->job !== null && ! $this->job instanceof SyncJob && Config::string('sentiment.model_manifest_dir') !== '') {
            try {
                SentimentQueue::dispatch($this->workspaceId);
            } catch (Throwable $e) {
                Log::error('Sentiment dispatch failed.', ['workspace' => $this->workspaceId, 'exception' => $e::class]);
            }
        }

        $this->process($processor);
    }
}
