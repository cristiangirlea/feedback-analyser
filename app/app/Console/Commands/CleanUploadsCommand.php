<?php

namespace App\Console\Commands;

use App\Imports\UploadCleanup;
use Illuminate\Console\Command;

/**
 * Runs on the schedule. It takes no workspace: the disk names the workspace of each upload,
 * and each one is looked at inside its own workspace.
 */
final class CleanUploadsCommand extends Command
{
    protected $signature = 'imports:clean-uploads';

    protected $description = 'Delete the uploads of imports that have ended, and of failed or stalled ones once their hours are over';

    public function handle(UploadCleanup $cleanup): int
    {
        $this->line(sprintf('uploads deleted: %d', $cleanup->sweep()));

        if ($cleanup->failures() === 0) {
            return self::SUCCESS;
        }

        // The rest was dealt with all the same; the next run tries these again.
        $this->line(sprintf('could not be dealt with: %d', $cleanup->failures()));

        return self::FAILURE;
    }
}
