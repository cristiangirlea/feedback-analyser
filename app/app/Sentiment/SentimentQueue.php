<?php

namespace App\Sentiment;

use App\Embedding\EmbeddingQueue;
use App\Jobs\SentimentWorkspaceJob;

final class SentimentQueue extends EmbeddingQueue
{
    protected const string MARK = 'sentiment_queued_until';

    protected const string JOB = SentimentWorkspaceJob::class;
}
