<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\LeaseLost;
use App\Masking\MaskingClock;
use App\Masking\ModelProvenance;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use App\Themes\ThemeCentres;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpAiBridge\Client;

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
    public const string DONE = 'done';

    // The run's time is up with texts still pending; the next run goes on at once.
    public const string MORE = 'more';

    // The bridge is out of reach, full or failing; the next run waits.
    public const string PAUSED = 'paused';

    // Paused until a maintainer acts; no run is queued, and the scheduled resume tries again.
    public const string STOPPED = 'stopped';

    // Another run holds the workspace's lease.
    public const string BUSY = 'busy';

    // With MORE: the run's time went on deleting the vectors a switch left behind.
    public const string OLD_VECTORS_LEFT = 'old_vectors_left';

    // Old vectors deleted in one statement.
    public const int CLEANUP_BATCH = 1000;

    // Why the stage paused, for the log and the run's record: codes only.
    public const string BRIDGE_UNAVAILABLE = 'bridge_unavailable';

    public const string BRIDGE_REFUSED = 'bridge_refused';

    public const string BRIDGE_NOT_CONFIGURED = 'bridge_not_configured';

    public const string BRIDGE_FAILING = 'bridge_failing';

    public const string BRIDGE_INTERRUPTED = 'bridge_interrupted';

    public const string INVALID_ANSWER = 'bridge_invalid_answer';

    public const string PROVENANCE_MISSING = 'model_provenance_missing';

    // The bridge or the manifest names a model other than the workspace's current one.
    public const string REEMBED_NEEDED = 'reembed_needed';

    // A run ended without storing a batch: its setup or the bridge took its time.
    public const string NO_TIME = 'run_too_short';

    // A run that stored nothing waits at least this before the next, so a run that cannot get a batch through never spins.
    public const int IDLE_MIN_SECONDS = 5;

    // The longest least delay, so a stage that stores nothing still tries again every five minutes.
    public const int IDLE_MAX_SECONDS = 300;

    // Pauses that a run on the queue cannot end by waiting.
    private const array FOR_A_MAINTAINER = [self::BRIDGE_REFUSED, self::BRIDGE_NOT_CONFIGURED, self::PROVENANCE_MISSING, self::REEMBED_NEEDED];

    public const string TASK = 'embed';

    // A rebuild with nothing left to embed sends this, never a customer's text, to learn which model the bridge serves.
    public const string PROBE_TEXT = 'A short sentence that asks which model answers.';

    private const string PROBE = 'probe';

    // What the end of a rebuild found, besides a pause's code.
    private const string SWITCHED = 'switched';

    private const string OTHER_MODEL = 'other_model';

    public function __construct(
        private PendingTexts $pending,
        private Embedder $embedder,
        private EmbeddingLease $lease,
        private BridgeCalls $calls,
        private MaskingClock $clock,
        private WorkspaceLocks $locks,
    ) {}

    /**
     * One run in the current workspace, under its lease. A run that finds another's lease or a
     * pause touches nothing; the rebuild goes past a pause, never past a lease.
     *
     * @param  float  $until  clock time after which no new batch is started
     * @param  float  $deadline  clock time by which every wait for the bridge has ended
     * @return array{string, int, string|null, int} the outcome, the seconds to wait, the pause's code, and the vectors stored
     */
    public function run(int $workspaceId, float $until, float $deadline, bool $rebuild = false): array
    {
        $token = $this->lease->take($workspaceId, pastPause: $rebuild);

        if ($token === null) {
            $wait = $this->lease->waitFor($workspaceId);

            if ($rebuild) {
                return [self::BUSY, $wait, null, 0];
            }

            return $wait > 0 ? [self::PAUSED, $wait, null, 0] : [self::DONE, 0, null, 0];
        }

        try {
            return $this->work($workspaceId, $token, $until, $deadline, $rebuild);
        } catch (LeaseLost) {
            // Another run holds the workspace now and goes on; a rebuild must say it did not finish.
            return [$rebuild ? self::BUSY : self::DONE, 0, null, 0];
        } finally {
            $this->lease->release($workspaceId, $token);
        }
    }

    /**
     * @return array{string, int, string|null, int}
     */
    private function work(int $workspaceId, string $token, float $until, float $deadline, bool $rebuild): array
    {
        $workspace = Workspace::query()->find($workspaceId);

        if ($workspace === null) {
            return [self::DONE, 0, null, 0];
        }

        $started = now()->utc();

        // Before anything reads vectors by model: a rebuild would take the old model's for staged ones.
        if ($workspace->embed_cleanup_pending && ! $this->removeOld($workspaceId, $token, $until)) {
            return [self::MORE, 0, self::OLD_VECTORS_LEFT, 0];
        }

        $current = $workspace->embedding_model_id === null ? null : RegisteredModel::query()->find($workspace->embedding_model_id);
        $counts = ['batches' => 0, 'texts_sent' => 0, 'vectors_stored' => 0, 'wrong_answers' => 0, 'faults' => 0];
        $retries = max(0, Config::integer('masking.retries'));
        $limit = min(Client::MAX_TEXTS, max(1, Config::integer('embedding.batch_texts')));
        // A key never sent before: this run's lease is new, and its count goes up with every submission.
        $sent = 0;
        $nextKey = function () use ($workspaceId, $token, &$sent): string {
            return 'fa-embed-'.$workspaceId.'-'.substr(str_replace('-', '', $token), 0, 16).'-'.(++$sent);
        };
        $provenance = $rebuild ? ModelProvenance::embed() : null;
        $client = null;
        // The model the run stores under: the current one, or for a rebuild the one it began before.
        $target = $rebuild ? ($provenance === null ? null : self::rebuildUnder($provenance, $current)) : $current?->id;
        // The model the bridge named in its last answer of this run: a rebuild switches only to that one.
        $served = null;
        $stop = $rebuild && $provenance === null ? [self::PAUSED, self::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')] : null;

        while ($stop === null) {
            if ($this->clock->now() >= $until) {
                $stop = [self::MORE, null, 0];
                break;
            }

            $items = $this->pending->next($target, $limit);
            $probing = false;

            if ($items === []) {
                if (! $rebuild) {
                    $stop = [self::DONE, null, 0];
                    break;
                }

                // An answer of this run set the target and the files with it.
                if ($served !== null) {
                    $switch = $this->switchTo($workspaceId, $token, $target, $served, $provenance);

                    if ($switch === self::SWITCHED) {
                        // What is left when the time is up waits for the next run, which the scheduled resume queues.
                        $this->removeOld($workspaceId, $token, $until);
                        $stop = [self::DONE, null, 0];
                        break;
                    }

                    if ($switch !== self::OTHER_MODEL) {
                        $stop = [self::PAUSED, $switch, Config::integer('masking.pause_seconds')];
                        break;
                    }

                    $served = null;

                    continue;
                }

                $items = [['kind' => self::PROBE, 'id' => 0, 'ordinal' => 0, 'windows' => 1, 'chars' => null, 'text' => self::PROBE_TEXT]];
                $probing = true;
            }

            // Read only once a text needs the bridge.
            $provenance ??= ModelProvenance::embed();

            if ($provenance === null) {
                $stop = [self::PAUSED, self::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')];
                break;
            }

            // New model files: nothing is sent until the rebuild.
            if (! $rebuild && $current !== null && ($current->revision !== $provenance['revision'] || $current->file_hash !== $provenance['file_hash'])) {
                $stop = [self::PAUSED, self::REEMBED_NEEDED, Config::integer('masking.pause_seconds')];
                break;
            }

            $client ??= $this->calls->client();

            if ($client === null) {
                $stop = [self::PAUSED, self::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds')];
                break;
            }

            // A batch this run could not wait out is left to the next run, which has the time.
            if (! $this->calls->fits($deadline, Embedder::batchMs())) {
                // A fresh run whose setup took more than EmbeddingSettings::SETUP_RESERVE_MS would requeue without progress, so it waits.
                $stop = $counts['texts_sent'] === 0 ? [self::PAUSED, self::NO_TIME, Config::integer('masking.pause_seconds')] : [self::MORE, null, 0];
                break;
            }

            $items = Batch::fill($items, Config::integer('embedding.task_timeout_ms'));
            $counts['texts_sent'] += count($items);
            $outcome = $this->embedder->embed($client, array_column($items, 'text'), $nextKey, $deadline, queued: ! $rebuild);

            if ($outcome->kind === EmbedOutcome::EMBEDDED) {
                $stored = $this->store($workspaceId, $token, $items, $outcome, $provenance, $rebuild);

                if (is_string($stored)) {
                    $stop = [self::PAUSED, $stored, Config::integer('masking.pause_seconds')];
                    break;
                }

                $served = $outcome->model;
                $before = $target;
                [$count, $target] = $stored;
                $counts['batches']++;
                $counts['vectors_stored'] += $count;

                // Nothing stored under a model already known, as for texts deleted meanwhile: the next run looks again.
                if (! $probing && $count === 0 && $target === $before) {
                    $stop = [self::MORE, null, 0];
                }
            } elseif ($outcome->kind === EmbedOutcome::WRONG) {
                $counts['wrong_answers']++;
                Log::warning('Embedding answer refused.', ['workspace' => $workspaceId, 'texts' => count($items)]);

                if ($counts['wrong_answers'] > $retries) {
                    $stop = [self::PAUSED, self::INVALID_ANSWER, Config::integer('masking.pause_seconds')];
                }
            } elseif ($outcome->kind === EmbedOutcome::FAULTED) {
                $counts['faults']++;

                if ($counts['faults'] > $retries) {
                    $stop = [self::PAUSED, self::BRIDGE_FAILING, Config::integer('masking.pause_seconds')];
                }
            } elseif ($outcome->kind === EmbedOutcome::INTERRUPTED) {
                $stop = [self::PAUSED, self::BRIDGE_INTERRUPTED, Config::integer('masking.pause_seconds')];
            } elseif ($outcome->kind === EmbedOutcome::PAUSED) {
                $stop = [self::PAUSED, (string) $outcome->pauseReason, $outcome->delaySeconds];
            } else {
                $stop = [self::MORE, null, 0];
            }
        }

        // The count after this run, when it changes: only a queued run that stored nothing and queues the next counts.
        $idleAfter = null;

        if (! $rebuild && $counts['vectors_stored'] === 0 && in_array($stop[0], [self::MORE, self::PAUSED], true) && ! in_array($stop[1], self::FOR_A_MAINTAINER, true)) {
            $stop = self::afterNoProgress($stop, $workspace->embed_idle_runs);
            $idleAfter = $workspace->embed_idle_runs + 1;
        } elseif (! $rebuild && $stop[0] === self::PAUSED && in_array($stop[1], [BridgeCalls::BUSY, BridgeCalls::UNREACHABLE], true)) {
            $stop = self::toWholeSeconds($stop);
        }

        return $this->end($workspaceId, $token, $stop, $counts, $rebuild, $target, $started, $idleAfter);
    }

    /**
     * The pause of a queued run that stored nothing: its own code (`run_too_short` when it had
     * none) for the longest of its wait and idleDelay(), so the next run never starts at once.
     *
     * @param  array{string, string|null, int}  $stop
     * @return array{string, string|null, int}
     */
    private static function afterNoProgress(array $stop, int $idleRuns): array
    {
        [$outcome, $reason, $seconds] = $stop;

        if ($outcome === self::MORE) {
            [$reason, $seconds] = [self::NO_TIME, Config::integer('masking.pause_seconds')];
        }

        return self::toWholeSeconds([self::PAUSED, $reason, max($seconds, self::idleDelay($idleRuns))]);
    }

    /**
     * The queue and the pause keep whole seconds and drop the fraction of now, which would end
     * the wait early, so a wait that starts part-way through a second gets one more.
     *
     * @param  array{string, string|null, int}  $stop
     * @return array{string, string|null, int}
     */
    private static function toWholeSeconds(array $stop): array
    {
        return now()->micro > 0 ? [$stop[0], $stop[1], $stop[2] + 1] : $stop;
    }

    // The least wait after a run that stored nothing: doubling with each such run in a row, up to the cap.
    public static function idleDelay(int $idleRuns): int
    {
        return min(self::IDLE_MAX_SECONDS, self::IDLE_MIN_SECONDS * 2 ** min(max(0, $idleRuns), 16));
    }

    /**
     * The record of the run, and for a pause its end and the runs in a row that stored nothing on
     * the workspace, and the log line.
     *
     * @param  array{string, string|null, int}  $stop
     * @param  array<string, int>  $counts
     * @param  int|null  $idleAfter  the runs in a row that stored nothing, counting this one; null to leave the count
     * @return array{string, int, string|null, int}
     */
    private function end(int $workspaceId, string $token, array $stop, array $counts, bool $rebuild, ?int $target, Carbon $started, ?int $idleAfter = null): array
    {
        [$outcome, $reason, $seconds] = $stop;

        if ($outcome === self::PAUSED) {
            DB::transaction(function () use ($workspaceId, $token, $seconds, $idleAfter): void {
                $this->locks->workspace();
                $this->lease->pause($this->locked($workspaceId, $token), $token, $seconds);

                if ($idleAfter !== null) {
                    Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['embed_idle_runs' => $idleAfter]));
                }
            });
            Log::warning('Embedding paused.', ['workspace' => $workspaceId, 'reason' => $reason, 'seconds' => $seconds]);
        }

        // A run that found nothing to send and did not pause has nothing to record.
        if ($counts['texts_sent'] > 0 || $outcome === self::PAUSED) {
            AnalysisRun::query()->create([
                'kind' => $rebuild ? 'embed_rebuild' : 'embed',
                'settings' => ['window_chars' => Config::integer('embedding.window_chars'), 'batch_texts' => Config::integer('embedding.batch_texts')],
                'model_versions' => $target === null ? [] : [self::TASK => $target],
                'counts' => $counts,
                'status' => $outcome === self::PAUSED ? 'paused' : $outcome,
                'reason' => $reason,
                'started_at' => $started,
                'finished_at' => now()->utc(),
            ]);
        }

        if ($outcome === self::PAUSED && in_array($reason, self::FOR_A_MAINTAINER, true)) {
            return [self::STOPPED, $seconds, $reason, $counts['vectors_stored']];
        }

        return [$outcome, $seconds, $reason, $counts['vectors_stored']];
    }

    /**
     * The vectors of one batch, in one transaction under the workspace's lock, for a run that
     * still holds the lease, and only while the manifest still names the files the run began
     * with: the bridge reports a model's name only, so the files are the manifest's word. Outside
     * a rebuild a vector is stored only under the workspace's current model, which the first
     * stored vector sets; any other model stores nothing. A comment's window 0 is stored only
     * beside every other window of it, of the same size; a set left part-way under another size
     * is deleted first. Texts deleted meanwhile and vectors stored meanwhile are left out.
     *
     * @param  list<Pending>  $items
     * @param  array{revision: string, file_hash: string}  $provenance
     * @return array{int, int}|string the vectors stored and the model they carry, or the code to pause with
     */
    private function store(int $workspaceId, string $token, array $items, EmbedOutcome $outcome, array $provenance, bool $rebuild): array|string
    {
        return DB::transaction(function () use ($workspaceId, $token, $items, $outcome, $provenance, $rebuild): array|string {
            $this->locks->workspace();
            $locked = $this->locked($workspaceId, $token);
            $manifest = ModelProvenance::embed();

            if ($manifest === null) {
                return self::PROVENANCE_MISSING;
            }

            // New files fetched while the batch was out: the answer may come from either.
            if ($manifest !== $provenance) {
                return self::REEMBED_NEEDED;
            }

            $current = $locked->embedding_model_id === null ? null : RegisteredModel::query()->find($locked->embedding_model_id);

            if (! $rebuild && $current !== null) {
                if ($current->name !== $outcome->model || $current->revision !== $provenance['revision'] || $current->file_hash !== $provenance['file_hash']) {
                    return self::REEMBED_NEEDED;
                }

                $modelId = $current->id;
            } else {
                // Registered only by a run that may store; the registry sits above a workspace.
                $modelId = RegisteredModel::query()->createOrFirst(['task' => self::TASK, 'name' => $outcome->model, 'revision' => $provenance['revision'], 'file_hash' => $provenance['file_hash']])->id;

                if (! $rebuild) {
                    Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['embedding_model_id' => $modelId]));
                }
            }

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

            // Progress: the next run that stores nothing waits the shortest delay again.
            if ($stored > 0 && $locked->embed_idle_runs !== 0) {
                Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['embed_idle_runs' => 0]));
            }

            return [$stored, $modelId];
        });
    }

    /**
     * The end of a rebuild, once the run found every text with its vector under the target, in
     * one short transaction under the workspace's lock: when the target is the model the bridge
     * answered with in this run with the files the manifest names now, it becomes current and the
     * workspace is marked for the deletion of every other model's vectors, which comes after,
     * outside the lock. A text stored since the run looked is embedded under the new model by the
     * stage, as any new text is. Anything else changes nothing: a staged model the bridge no longer
     * serves, or new files, which pause the rebuild.
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     * @return string SWITCHED, OTHER_MODEL, or the code to pause with
     */
    private function switchTo(int $workspaceId, string $token, int $target, string $served, array $provenance): string
    {
        return DB::transaction(function () use ($workspaceId, $token, $target, $served, $provenance): string {
            $this->locks->workspace();
            $this->locked($workspaceId, $token);
            $manifest = ModelProvenance::embed();

            if ($manifest === null) {
                return self::PROVENANCE_MISSING;
            }

            if ($manifest !== $provenance) {
                return self::REEMBED_NEEDED;
            }

            $model = RegisteredModel::query()->find($target);

            if ($model === null || $model->name !== $served || $model->revision !== $provenance['revision'] || $model->file_hash !== $provenance['file_hash']) {
                return self::OTHER_MODEL;
            }

            ThemeCentres::rebuild($target);
            Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update(['theme_passes' => null, 'embedding_model_id' => $target, 'embed_paused_until' => null, 'embed_cleanup_pending' => true]));
            Log::info('Embeddings rebuilt.', ['workspace' => $workspaceId, 'model' => $target]);

            return self::SWITCHED;
        });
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

    /**
     * The model a rebuild that stopped part-way went on with: one of these model files, not the
     * current one, with vectors in the workspace. Null when there is none, and the first answer names it.
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     */
    private static function rebuildUnder(array $provenance, ?RegisteredModel $current): ?int
    {
        $id = RegisteredModel::query()
            ->where('task', self::TASK)->where('revision', $provenance['revision'])->where('file_hash', $provenance['file_hash'])
            ->where('id', '!=', $current->id ?? 0)
            ->whereIn('id', Embedding::query()->select('model_id'))
            ->orderByDesc('id')
            ->value('id');

        return is_int($id) ? $id : null;
    }

    // The workspace row, read after its lock, for a write of the run that holds the lease.
    private function locked(int $workspaceId, string $token): Workspace
    {
        $locked = Workspace::query()->find($workspaceId);

        if ($locked === null) {
            throw new LeaseLost;
        }

        EmbeddingLease::hold($locked, $token);

        return $locked;
    }
}
