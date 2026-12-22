<?php

namespace App\Console\Commands;

use App\Console\WorkspaceCommand;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\EmbeddingSettings;
use App\Masking\MaskingClock;
use App\Models\Embedding;
use Illuminate\Support\Facades\Config;

/**
 * Embeds every comment and segment of one workspace under the model the bridge has now, beside
 * the old vectors, and only once every one has its new vector makes that model current and
 * deletes the old ones after. Run it again after a stop: it goes on from where it was.
 */
final class RebuildEmbeddingsCommand extends WorkspaceCommand
{
    protected $signature = 'embeddings:rebuild';

    protected $description = 'Embed every text of the workspace under the bridge\'s current model, then switch to it';

    protected function handleInWorkspace(int $workspaceId): int
    {
        $processor = app(EmbeddingProcessor::class);
        $clock = app(MaskingClock::class);

        while (true) {
            $started = $clock->now();
            [$outcome, $wait, $reason, $stored] = $processor->run($workspaceId, $started + Config::integer('embedding.job_seconds'), $started + max(1, Config::integer('embedding.job_timeout') - EmbeddingSettings::END_MARGIN_SECONDS), rebuild: true);

            if ($outcome === EmbeddingProcessor::DONE) {
                $this->line(sprintf('Rebuilt. Vectors of the current model: %d', Embedding::query()->ofCurrentModel()->count()));

                return self::SUCCESS;
            }

            if ($outcome === EmbeddingProcessor::BUSY) {
                $this->error(sprintf('Another embedding run works in this workspace. Try again in %d seconds.', max(1, $wait)));

                return self::FAILURE;
            }

            // A run that ran out of time and stored nothing waited on a slow bridge; the next would too. One that spent it deleting old vectors goes on.
            if ($outcome === EmbeddingProcessor::MORE && $stored === 0 && $reason !== EmbeddingProcessor::OLD_VECTORS_LEFT) {
                $this->error('The rebuild stored nothing in a whole run. The old vectors stay current; run it again to go on.');

                return self::FAILURE;
            }

            if ($outcome !== EmbeddingProcessor::MORE) {
                $this->error(sprintf('The rebuild paused (%s). The old vectors stay current; run it again to go on.', (string) $reason));

                return self::FAILURE;
            }
        }
    }
}
