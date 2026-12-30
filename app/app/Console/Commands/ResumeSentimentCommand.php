<?php

namespace App\Console\Commands;

use App\Sentiment\SentimentResume;
use Illuminate\Console\Command;

/**
 * Runs on the schedule. It takes no workspace: the workspaces are listed by id, and each is
 * looked at inside itself.
 */
final class ResumeSentimentCommand extends Command
{
    protected $signature = 'sentiment:resume';

    protected $description = 'Queue sentiment for every workspace with unlabelled texts, unless it is paused or a run works there';

    public function handle(SentimentResume $resume): int
    {
        $this->line(sprintf('workspaces with pending texts: %d', $resume->resume()));

        if ($resume->failures() === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('could not be dealt with: %d', $resume->failures()));

        return self::FAILURE;
    }
}
