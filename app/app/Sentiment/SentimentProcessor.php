<?php

namespace App\Sentiment;

use App\Bridge\BridgeCalls;
use App\Embedding\BatchOutcome;
use App\Embedding\PendingTexts;
use App\Embedding\ProcessesTexts;
use App\Embedding\TextBatchClient;
use App\Masking\MaskingClock;
use App\Models\Comment;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** @phpstan-import-type Pending from PendingTexts */
final readonly class SentimentProcessor
{
    use ProcessesTexts {
        run as private runStage;
    }

    public const string TASK = 'classify';

    public const string REBUILD_NEEDED = 'sentiment_rebuild_needed';

    private const string MODEL_CHANGED = self::REBUILD_NEEDED;

    private const string MODEL_COLUMN = 'sentiment_model_id';

    private const string IDLE_COLUMN = 'sentiment_idle_runs';

    private const string STAGE = 'sentiment';

    private const string TITLE = 'Sentiment';

    private const string REBUILT = 'Sentiment rebuilt.';

    private const string LENGTH = 'text_chars';

    private const string STORED = 'labels_stored';

    private const string ROWS = Sentiment::class;

    private const int DERIVED_PER_TRANSACTION = 32;

    public function __construct(
        private SentimentTexts $pending,
        private TextBatchClient $client,
        private SentimentLease $lease,
        private BridgeCalls $calls,
        private MaskingClock $clock,
        private WorkspaceLocks $locks,
    ) {}

    /** @return array{string, int, string|null, int} */
    public function run(int $workspaceId, float $until, float $deadline, bool $rebuild = false): array
    {
        try {
            return $this->runStage($workspaceId, $until, $deadline, $rebuild);
        } catch (Throwable) {
            // A transport or database exception can contain the request or the bindings.
            throw new RuntimeException('sentiment_failed');
        }
    }

    private function prepare(Workspace $workspace, string $token, float $until): bool
    {
        return true;
    }

    private function afterSwitch(int $workspaceId, string $token, float $until): void {}

    private function promote(int $workspaceId, int $target): bool
    {
        if (! $this->pending->complete($target)) {
            return false;
        }

        Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['sentiment_model_id' => $target, 'sentiment_paused_until' => null]));
        Sentiment::query()->where('model_id', '!=', $target)->delete();

        return true;
    }

    /** @param list<Pending> $items */
    private function saveBatch(array $items, BatchOutcome $outcome, int $modelId): int
    {
        $answers = $outcome->classification->results ?? [];
        $stored = 0;

        foreach ($items as $index => $item) {
            $id = $item['id'];
            $comment = $item['kind'] === PendingTexts::COMMENT;

            if ($item['kind'] === self::PROBE || ! ($comment ? Comment::query() : Segment::query())->whereKey($id)->exists()) {
                continue;
            }

            $answer = $answers[$index];
            $label = Sentiment::query()->firstOrCreate([
                'comment_id' => $comment ? $id : null,
                'segment_id' => $comment ? null : $id,
                'model_id' => $modelId,
            ], ['label' => $answer['label'], 'score' => json_encode($answer['score'], JSON_THROW_ON_ERROR)]);

            $stored += (int) $label->wasRecentlyCreated;
        }

        return $stored;
    }

    private function derive(int $workspaceId, string $token, int $target, bool $rebuild): int|string
    {
        if (! $this->pending->ready($target)->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($workspaceId, $token, $target, $rebuild): int|string {
            $this->locks->workspace();
            $locked = $this->locked($workspaceId, $token);
            $manifest = self::manifest();
            $model = RegisteredModel::query()->findOrFail($target);

            if ($manifest === null) {
                return self::PROVENANCE_MISSING;
            }

            if ($model->revision !== $manifest['revision'] || $model->file_hash !== $manifest['file_hash'] || (! $rebuild && $locked->sentiment_model_id !== $target)) {
                return self::MODEL_CHANGED;
            }

            $ids = $this->pending->ready($target)->limit(self::DERIVED_PER_TRANSACTION)->pluck('id');

            foreach ($ids as $id) {
                $segments = Segment::query()->where('comment_id', $id)->select('id');
                $labels = Sentiment::query()->whereIn('segment_id', $segments);
                if ($rebuild) {
                    $labels->where('model_id', $target);
                } else {
                    $labels->ofCurrentModel();
                }

                // The first maximum wins a tie.
                $sums = ['negative' => 0.0, 'neutral' => 0.0, 'positive' => 0.0];

                // Decimal sums keep equal probabilities tied across different segment counts.
                $totals = $labels->selectRaw('label, sum(score::numeric) as total')->groupBy('label')->pluck('total', 'label');

                foreach ($totals as $label => $total) {
                    $sums[$label] = (float) $total;
                }

                $winner = max($sums);
                Sentiment::query()->create([
                    'comment_id' => $id,
                    'model_id' => $target,
                    'label' => array_search($winner, $sums, true),
                    'score' => json_encode($winner / array_sum($sums), JSON_THROW_ON_ERROR),
                    'derived' => true,
                ]);
            }

            if ($ids->isNotEmpty() && $locked->sentiment_idle_runs !== 0) {
                Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['sentiment_idle_runs' => 0]));
            }

            return $ids->count();
        });
    }
}
