<?php

namespace App\Console\Commands;

use App\Masking\MaskingResume;
use Illuminate\Console\Command;

/**
 * Runs on the schedule. It takes no workspace: the disk names the workspace of each upload,
 * and each import is looked at inside its own workspace.
 */
final class ResumeMaskingCommand extends Command
{
    protected $signature = 'imports:resume-masking';

    protected $description = 'Queue the masking of every parsed import with pending rows that has no run waiting';

    public function handle(MaskingResume $resume): int
    {
        $this->line(sprintf('imports with pending rows: %d', $resume->resume()));

        if ($resume->failures() === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('could not be dealt with: %d', $resume->failures()));

        return self::FAILURE;
    }
}
