<?php

namespace App\Sentiment;

use App\Embedding\EmbeddingLease;

final class SentimentLease extends EmbeddingLease
{
    protected const string PREFIX = 'sentiment';

    protected const string CONFIG = 'sentiment';
}
