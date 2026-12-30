<?php

namespace App\Jobs;

use App\Sentiment\SentimentProcessor;
use App\Sentiment\SentimentQueue;

final class SentimentWorkspaceJob extends TextWorkspaceJob
{
    protected const string STAGE = 'sentiment';

    protected const string QUEUE = SentimentQueue::class;

    public function handle(SentimentProcessor $processor): void
    {
        $this->process($processor);
    }
}
