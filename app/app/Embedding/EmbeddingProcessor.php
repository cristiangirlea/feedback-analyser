<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\MaskingClock;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use App\Themes\ThemeCentres;

/**
 * The work of the embedding stage in one workspace. A run takes the workspace's lease, sends the
 * masked texts that have no vector under the workspace's model to the bridge, a batch at a time,
 * checks each answer and stores its vectors in one transaction per batch, under the workspace's
 * lock. It stores nothing under a model other than the workspace's current one: a new model
 * waits for the rebuild, which embeds everything under it beside the old vectors and only then,
 * in one short transaction, makes it current; the old vectors are deleted after, in batches, by
 * that run or the next. A bridge problem pauses the stage; it never marks a text as failed.
 *
 * @phpstan-import-type Pending from PendingTexts
 */
final readonly class EmbeddingProcessor
{
    use ProcessesTexts;

    public const string TASK = 'embed';

    public const string REEMBED_NEEDED = 'reembed_needed';

    private const string MODEL_CHANGED = self::REEMBED_NEEDED;

    private const string MODEL_COLUMN = 'embedding_model_id';

    private const string IDLE_COLUMN = 'embed_idle_runs';

    private const string STAGE = 'embedding';

    private const string TITLE = 'Embedding';

    private const string REBUILT = 'Embeddings rebuilt.';

    private const string LENGTH = 'window_chars';

    private const string STORED = 'vectors_stored';

    private const string ROWS = Embedding::class;

    public function __construct(
        private PendingTexts $pending,
        private TextBatchClient $client,
        private EmbeddingLease $lease,
        private BridgeCalls $calls,
        private MaskingClock $clock,
        private WorkspaceLocks $locks,
    ) {}

    private function prepare(Workspace $workspace, string $token, float $until): bool
    {
        return ! $workspace->embed_cleanup_pending || $this->removeOld($workspace->id, $token, $until);
    }

    private function derive(int $workspaceId, string $token, int $target, bool $rebuild): int
    {
        return 0;
    }

    private function promote(int $workspaceId, int $target): bool
    {
        ThemeCentres::rebuild($target);
        Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['theme_passes' => null, 'embedding_model_id' => $target, 'embed_paused_until' => null, 'embed_cleanup_pending' => true]));

        return true;
    }

    private function afterSwitch(int $workspaceId, string $token, float $until): void
    {
        $this->removeOld($workspaceId, $token, $until);
    }

    /** @param list<Pending> $items */
    private function saveBatch(array $items, BatchOutcome $outcome, int $modelId): int
    {
        $byKind = fn (string $kind): array => array_values(array_unique(array_column(array_filter($items, fn (array $item): bool => $item['kind'] === $kind), 'id')));
        $live = [
            PendingTexts::COMMENT => array_flip(Comment::query()->whereIn('id', $byKind(PendingTexts::COMMENT))->pluck('id')->all()),
            PendingTexts::SEGMENT => array_flip(Segment::query()->whereIn('id', $byKind(PendingTexts::SEGMENT))->pluck('id')->all()),
        ];
        $complete = [];
        $stale = [];
        $chars = array_column(array_filter($items, fn (array $item): bool => $item['kind'] === PendingTexts::COMMENT), 'chars', 'id');

        foreach (Embedding::query()->where('model_id', $modelId)->whereIn('comment_id', array_keys($chars))->get(['id', 'comment_id', 'window_ordinal', 'window_chars'])->groupBy('comment_id') as $commentId => $windows) {
            if ($windows->contains(fn (Embedding $window): bool => $window->window_ordinal === 0)) {
                $complete[$commentId] = true;

                continue;
            }

            // Cut with another size: its ordinals name other windows now, so the set is cut again whole.
            $stale = [...$stale, ...$windows->filter(fn (Embedding $window): bool => $window->window_chars !== $chars[$commentId])->pluck('id')->all()];
        }

        if ($stale !== []) {
            Embedding::query()->whereKey($stale)->delete();
        }

        $have = [];

        foreach (Embedding::query()->where('model_id', $modelId)->where(fn ($query) => $query->whereIn('comment_id', $byKind(PendingTexts::COMMENT))->orWhereIn('segment_id', $byKind(PendingTexts::SEGMENT)))->get(['comment_id', 'segment_id', 'window_ordinal']) as $vector) {
            $have[$vector->comment_id === null ? "segment:{$vector->segment_id}:0" : "comment:{$vector->comment_id}:{$vector->window_ordinal}"] = true;
        }

        $stored = 0;

        foreach ($items as $index => $item) {
            $key = "{$item['kind']}:{$item['id']}:{$item['ordinal']}";

            if (! isset($live[$item['kind']][$item['id']]) || isset($have[$key]) || ($item['kind'] === PendingTexts::COMMENT && isset($complete[$item['id']]))) {
                continue;
            }

            // Window 0 says the comment is done, so it waits for every other window.
            if ($item['kind'] === PendingTexts::COMMENT && $item['ordinal'] === 0) {
                for ($ordinal = 1; $ordinal < $item['windows']; $ordinal++) {
                    if (! isset($have["comment:{$item['id']}:{$ordinal}"])) {
                        continue 2;
                    }
                }
            }

            Embedding::query()->create([
                'comment_id' => $item['kind'] === PendingTexts::COMMENT ? $item['id'] : null,
                'segment_id' => $item['kind'] === PendingTexts::SEGMENT ? $item['id'] : null,
                'window_ordinal' => $item['ordinal'],
                'window_chars' => $item['kind'] === PendingTexts::COMMENT ? $item['chars'] : null,
                'model_id' => $modelId,
                'embedding' => '['.implode(',', $outcome->vectors[$index]).']',
            ]);
            $have[$key] = true;
            $stored++;
        }

        return $stored;
    }

    /**
     * Deletes the vectors of every model but the current one, CLEANUP_BATCH at a time, each batch
     * one statement outside the workspace's lock, until none is left or the time is up. Each
     * statement deletes only while this run holds the lease, so a run that lost it never meets
     * vectors a later rebuild stages. True once none is left.
     */
    private function removeOld(int $workspaceId, string $token, float $until): bool
    {
        $holder = 'select w.embedding_model_id from workspaces w where w.id = ? and w.embed_lease = ? and w.embed_lease_until > ? and w.embed_cleanup_pending';

        while (true) {
            $batch = Embedding::query()->select('id')->whereRaw("model_id <> ({$holder})", [$workspaceId, $token, now()->utc()])->limit(self::CLEANUP_BATCH);
            $deleted = Embedding::query()->whereIn('id', $batch)->delete();

            if ($deleted < self::CLEANUP_BATCH) {
                // Cleared only by the holder of the lease, whose last statement found the rest.
                return Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->where('embed_lease', $token)->where('embed_lease_until', '>', now()->utc())
                    ->update(['embed_cleanup_pending' => false])) === 1;
            }

            if ($this->clock->now() >= $until) {
                return false;
            }
        }
    }
}
