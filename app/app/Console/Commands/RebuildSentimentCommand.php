<?php

namespace App\Console\Commands;

use App\Console\WorkspaceCommand;
use App\Embedding\EmbeddingSettings;
use App\Masking\MaskingClock;
use App\Models\Sentiment;
use App\Sentiment\SentimentProcessor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Labels every comment and segment of one workspace under the model the bridge has now, beside
 * the old labels, and only once every one has its new label makes that model current and
 * deletes the old ones in one transaction. Run it again after a stop: it goes on from where it was.
 */
final class RebuildSentimentCommand extends WorkspaceCommand
{
    protected $signature = 'sentiment:rebuild';

    protected $description = 'Label every text of the workspace under the bridge\'s current model, then switch to it';

    protected function handleInWorkspace(int $workspaceId): int
    {
        $processor = app(SentimentProcessor::class);
        $clock = app(MaskingClock::class);

        while (true) {
            $started = $clock->now();
            try {
                [$outcome, $wait, $reason, $stored] = $processor->run($workspaceId, $started + Config::integer('sentiment.job_seconds'), $started + max(1, Config::integer('sentiment.job_timeout') - EmbeddingSettings::END_MARGIN_SECONDS), rebuild: true);
            } catch (Throwable $e) {
                Log::error('Sentiment rebuild failed.', ['workspace' => $workspaceId, 'exception' => $e::class]);
                $this->error('The rebuild stopped on an error. The log has the exception class.');

                return self::FAILURE;
            }

            if ($outcome === SentimentProcessor::DONE) {
                $this->line(sprintf('Rebuilt. Labels of the current model: %d', Sentiment::query()->ofCurrentModel()->count()));

                return self::SUCCESS;
            }

            if ($outcome === SentimentProcessor::BUSY) {
                $this->error(sprintf('Another sentiment run works in this workspace. Try again in %d seconds.', max(1, $wait)));

                return self::FAILURE;
            }

            if ($outcome === SentimentProcessor::MORE && $stored === 0) {
                $this->error('The rebuild stored nothing in a whole run. The old labels stay current; run it again to go on.');

                return self::FAILURE;
            }

            if ($outcome !== SentimentProcessor::MORE) {
                $this->error(sprintf('The rebuild paused (%s). The old labels stay current; run it again to go on.', (string) $reason));

                return self::FAILURE;
            }
        }
    }
}
