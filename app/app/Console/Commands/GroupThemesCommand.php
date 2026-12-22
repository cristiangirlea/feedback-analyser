<?php

namespace App\Console\Commands;

use App\Themes\GroupingProcessor;
use App\Themes\ThemesSchedule;
use Illuminate\Console\Command;

/**
 * Runs on the schedule. It takes no workspace: the workspaces are listed by id, and each is
 * looked at inside itself.
 */
final class GroupThemesCommand extends Command
{
    protected $signature = 'themes:queue {mode : assign (new segments to existing themes) or group (the scheduled grouping)}';

    protected $description = 'Queue the grouping stage in every workspace with segments waiting for it';

    public function handle(ThemesSchedule $schedule): int
    {
        $mode = $this->argument('mode');

        if (! in_array($mode, [GroupingProcessor::ASSIGN, GroupingProcessor::GROUP], true)) {
            $this->error('The mode is assign or group.');

            return self::INVALID;
        }

        $this->line(sprintf('workspaces queued: %d', $schedule->queue($mode)));

        if ($schedule->failures() === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('could not be dealt with: %d', $schedule->failures()));

        return self::FAILURE;
    }
}
