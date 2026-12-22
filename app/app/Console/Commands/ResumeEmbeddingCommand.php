<?php

namespace App\Console\Commands;

use App\Embedding\EmbeddingResume;
use Illuminate\Console\Command;

/**
 * Runs on the schedule. It takes no workspace: the workspaces are listed by id, and each is
 * looked at inside itself.
 */
final class ResumeEmbeddingCommand extends Command
{
    protected $signature = 'embeddings:resume';

    protected $description = 'Queue the embedding of every workspace with texts that have no vector, unless it is paused or a run works there';

    public function handle(EmbeddingResume $resume): int
    {
        $this->line(sprintf('workspaces with pending texts: %d', $resume->resume()));

        if ($resume->failures() === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('could not be dealt with: %d', $resume->failures()));

        return self::FAILURE;
    }
}
