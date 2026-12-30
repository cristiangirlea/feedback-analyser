<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\LeaseLost;
use App\Masking\ModelProvenance;
use App\Models\AnalysisRun;
use App\Models\RegisteredModel;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpAiBridge\Client;

/**
 * Runs the stages that send stored texts to the bridge, with a lease, a model and a pause per workspace.
 *
 * @phpstan-import-type Pending from PendingTexts
 */
trait ProcessesTexts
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

    // A run ended without storing a batch: its setup or the bridge took its time.
    public const string NO_TIME = 'run_too_short';

    // A run that stored nothing waits at least this before the next, so a run that cannot get a batch through never spins.
    public const int IDLE_MIN_SECONDS = 5;

    // The longest least delay, so a stage that stores nothing still tries again every five minutes.
    public const int IDLE_MAX_SECONDS = 300;

    // Pauses that a run on the queue cannot end by waiting.
    private const array FOR_A_MAINTAINER = [self::BRIDGE_REFUSED, self::BRIDGE_NOT_CONFIGURED, self::PROVENANCE_MISSING, self::MODEL_CHANGED];

    // A rebuild with nothing left to embed sends this, never a customer's text, to learn which model the bridge serves.
    public const string PROBE_TEXT = 'A short sentence that asks which model answers.';

    private const string PROBE = 'probe';

    // What the end of a rebuild found, besides a pause's code.
    private const string SWITCHED = 'switched';

    private const string INCOMPLETE = 'sentiment_incomplete';

    private const string OTHER_MODEL = 'other_model';

    /**
     * One run in the current workspace, under its lease. A run that finds another's lease or a
     * pause touches nothing; the rebuild goes past a pause, never past a lease.
     *
     * @param  float  $until  clock time after which no new batch is started
     * @param  float  $deadline  clock time by which every wait for the bridge has ended
     * @return array{string, int, string|null, int} the outcome, the seconds to wait, the pause's code, and the rows stored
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
        if (! $this->prepare($workspace, $token, $until)) {
            return [self::MORE, 0, self::OLD_VECTORS_LEFT, 0];
        }

        $current = $workspace->{self::MODEL_COLUMN} === null ? null : RegisteredModel::query()->find($workspace->{self::MODEL_COLUMN});
        $counts = ['batches' => 0, 'texts_sent' => 0, self::STORED => 0, 'wrong_answers' => 0, 'faults' => 0];
        $retries = max(0, Config::integer('masking.retries'));
        $limit = min(Client::MAX_TEXTS, max(1, Config::integer(self::STAGE.'.batch_texts')));
        // A key never sent before: this run's lease is new, and its count goes up with every submission.
        $sent = 0;
        $nextKey = function () use ($workspaceId, $token, &$sent): string {
            return 'fa-'.self::TASK.'-'.$workspaceId.'-'.substr(str_replace('-', '', $token), 0, 16).'-'.(++$sent);
        };
        $checkFiles = $rebuild || (self::TASK === 'classify' && $current !== null);
        $provenance = $checkFiles ? self::manifest() : null;
        $client = null;
        // The model the run stores under: the current one, or for a rebuild the one it began before.
        $target = $rebuild ? ($provenance === null ? null : self::rebuildUnder($provenance, $current)) : $current?->id;
        // The model the bridge named in its last answer of this run: a rebuild switches only to that one.
        $served = null;
        $stop = $checkFiles && $provenance === null ? [self::PAUSED, self::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')] : null;

        if (! $rebuild && $current !== null && $provenance !== null && ($current->revision !== $provenance['revision'] || $current->file_hash !== $provenance['file_hash'])) {
            $stop = [self::PAUSED, self::MODEL_CHANGED, Config::integer('masking.pause_seconds')];
        }

        if ($stop !== null && ! $rebuild && self::TASK === 'classify' && ! $this->pending->hasWork($target)) {
            return [self::DONE, 0, null, 0];
        }

        while ($stop === null) {
            if ($this->clock->now() >= $until) {
                $stop = [self::MORE, null, 0];
                break;
            }

            $items = $this->pending->next($target, $limit);
            $probing = false;

            if ($items === [] && $target !== null) {
                $beforeDerivation = $counts[self::STORED];
                do {
                    $derived = $this->derive($workspaceId, $token, $target, $rebuild);

                    if (is_string($derived)) {
                        $stop = [self::PAUSED, $derived, Config::integer('masking.pause_seconds')];
                        break 2;
                    }

                    $counts[self::STORED] += $derived;
                } while ($derived > 0 && $this->clock->now() < $until);

                // Check for texts that arrived during derivation before finishing or switching models.
                if ($counts[self::STORED] > $beforeDerivation) {
                    continue;
                }
            }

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
                        $this->afterSwitch($workspaceId, $token, $until);
                        $stop = [self::DONE, null, 0];
                        break;
                    }

                    if ($switch === self::INCOMPLETE && $this->pending->next($target, 1) !== []) {
                        continue;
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
            $provenance ??= self::manifest();

            if ($provenance === null) {
                $stop = [self::PAUSED, self::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')];
                break;
            }

            // New model files: nothing is sent until the rebuild.
            if (self::TASK === 'embed' && ! $rebuild && $current !== null && ($current->revision !== $provenance['revision'] || $current->file_hash !== $provenance['file_hash'])) {
                $stop = [self::PAUSED, self::MODEL_CHANGED, Config::integer('masking.pause_seconds')];
                break;
            }

            $client ??= $this->calls->client();

            if ($client === null) {
                $stop = [self::PAUSED, self::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds')];
                break;
            }

            // A batch this run could not wait out is left to the next run, which has the time.
            if (! $this->calls->fits($deadline, TextBatchClient::batchMs(self::STAGE))) {
                // A fresh run whose setup took more than EmbeddingSettings::SETUP_RESERVE_MS would requeue without progress, so it waits.
                $stop = $counts['texts_sent'] === 0 && $counts[self::STORED] === 0 ? [self::PAUSED, self::NO_TIME, Config::integer('masking.pause_seconds')] : [self::MORE, null, 0];
                break;
            }

            $items = Batch::fill($items, Config::integer(self::STAGE.'.task_timeout_ms'), task: self::TASK);
            $counts['texts_sent'] += count($items);
            $outcome = $this->client->submit($client, array_column($items, 'text'), $nextKey, $deadline, queued: ! $rebuild, stage: self::STAGE);

            if ($outcome->kind === BatchOutcome::ACCEPTED) {
                $stored = $this->store($workspaceId, $token, $items, $outcome, $provenance, $rebuild);

                if (is_string($stored)) {
                    $stop = [self::PAUSED, $stored, Config::integer('masking.pause_seconds')];
                    break;
                }

                $served = $outcome->model;
                $before = $target;
                [$count, $target] = $stored;
                $counts['batches']++;
                $counts[self::STORED] += $count;

                // Nothing stored under a model already known, as for texts deleted meanwhile: the next run looks again.
                if (! $probing && $count === 0 && $target === $before) {
                    $stop = [self::MORE, null, 0];
                }
            } elseif ($outcome->kind === BatchOutcome::WRONG) {
                $counts['wrong_answers']++;
                Log::warning(self::TITLE.' answer refused.', ['workspace' => $workspaceId, 'texts' => count($items)]);

                if ($counts['wrong_answers'] > $retries) {
                    $stop = [self::PAUSED, self::INVALID_ANSWER, Config::integer('masking.pause_seconds')];
                }
            } elseif ($outcome->kind === BatchOutcome::FAULTED) {
                $counts['faults']++;

                if ($counts['faults'] > $retries) {
                    $stop = [self::PAUSED, self::BRIDGE_FAILING, Config::integer('masking.pause_seconds')];
                }
            } elseif ($outcome->kind === BatchOutcome::INTERRUPTED) {
                $stop = [self::PAUSED, self::BRIDGE_INTERRUPTED, Config::integer('masking.pause_seconds')];
            } elseif ($outcome->kind === BatchOutcome::PAUSED) {
                $stop = [self::PAUSED, (string) $outcome->pauseReason, $outcome->delaySeconds];
            } else {
                $stop = [self::MORE, null, 0];
            }
        }

        // The count after this run, when it changes: only a queued run that stored nothing and queues the next counts.
        $idleAfter = null;

        if (! $rebuild && $counts[self::STORED] === 0 && in_array($stop[0], [self::MORE, self::PAUSED], true) && ! in_array($stop[1], self::FOR_A_MAINTAINER, true)) {
            $stop = self::afterNoProgress($stop, $workspace->{self::IDLE_COLUMN});
            $idleAfter = $workspace->{self::IDLE_COLUMN} + 1;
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
                    Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update([self::IDLE_COLUMN => $idleAfter]));
                }
            });
            Log::warning(self::TITLE.' paused.', ['workspace' => $workspaceId, 'reason' => $reason, 'seconds' => $seconds]);
        }

        // A run that found nothing to send and did not pause has nothing to record.
        if ($counts['texts_sent'] > 0 || $counts[self::STORED] > 0 || $outcome === self::PAUSED) {
            $record = [
                'kind' => $rebuild ? self::TASK.'_rebuild' : self::TASK,
                'settings' => [self::LENGTH => Config::integer(self::STAGE.'.'.self::LENGTH), 'batch_texts' => Config::integer(self::STAGE.'.batch_texts')],
                'model_versions' => $target === null ? [] : [self::TASK => $target],
                'counts' => $counts,
                'status' => $outcome === self::PAUSED ? 'paused' : $outcome,
                'reason' => $reason,
                'started_at' => $started,
                'finished_at' => now()->utc(),
            ];

            if (self::TASK === 'classify') {
                DB::transaction(function () use ($workspaceId, $token, $record): void {
                    $this->locks->workspace();
                    $this->locked($workspaceId, $token);
                    AnalysisRun::query()->create($record);
                });
            } else {
                AnalysisRun::query()->create($record);
            }
        }

        if ($outcome === self::PAUSED && in_array($reason, self::FOR_A_MAINTAINER, true)) {
            return [self::STOPPED, $seconds, $reason, $counts[self::STORED]];
        }

        return [$outcome, $seconds, $reason, $counts[self::STORED]];
    }

    /**
     * The bridge names the model only, so the manifest must still match under the workspace lock.
     *
     * @param  list<Pending>  $items
     * @param  array{revision: string, file_hash: string}  $provenance
     * @return array{int, int}|string the rows stored and the model they carry, or the code to pause with
     */
    private function store(int $workspaceId, string $token, array $items, BatchOutcome $outcome, array $provenance, bool $rebuild): array|string
    {
        return DB::transaction(function () use ($workspaceId, $token, $items, $outcome, $provenance, $rebuild): array|string {
            $this->locks->workspace();
            $locked = $this->locked($workspaceId, $token);
            $manifest = self::manifest();

            if ($manifest === null) {
                return self::PROVENANCE_MISSING;
            }

            // New files fetched while the batch was out: the answer may come from either.
            if ($manifest !== $provenance) {
                return self::MODEL_CHANGED;
            }

            $current = $locked->{self::MODEL_COLUMN} === null ? null : RegisteredModel::query()->find($locked->{self::MODEL_COLUMN});

            if (! $rebuild && $current !== null) {
                if ($current->name !== $outcome->model || $current->revision !== $provenance['revision'] || $current->file_hash !== $provenance['file_hash']) {
                    return self::MODEL_CHANGED;
                }

                $modelId = $current->id;
            } else {
                // Registered only by a run that may store; the registry sits above a workspace.
                $modelId = RegisteredModel::query()->createOrFirst(['task' => self::TASK, 'name' => $outcome->model, 'revision' => $provenance['revision'], 'file_hash' => $provenance['file_hash']])->id;

                if (! $rebuild) {
                    Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update([self::MODEL_COLUMN => $modelId]));
                }
            }

            $stored = $this->saveBatch($items, $outcome, $modelId);

            // Progress: the next run that stores nothing waits the shortest delay again.
            if ($stored > 0 && $locked->{self::IDLE_COLUMN} !== 0) {
                Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->update([self::IDLE_COLUMN => 0]));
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
            $manifest = self::manifest();

            if ($manifest === null) {
                return self::PROVENANCE_MISSING;
            }

            if ($manifest !== $provenance) {
                return self::MODEL_CHANGED;
            }

            $model = RegisteredModel::query()->find($target);

            if ($model === null || $model->name !== $served || $model->revision !== $provenance['revision'] || $model->file_hash !== $provenance['file_hash']) {
                return self::OTHER_MODEL;
            }

            if (! $this->promote($workspaceId, $target)) {
                return self::INCOMPLETE;
            }
            Log::info(self::REBUILT, ['workspace' => $workspaceId, 'model' => $target]);

            return self::SWITCHED;
        });
    }

    /**
     * The model a stopped rebuild staged in this workspace under those files. Null when there is none, and the first answer names it.
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     */
    private static function rebuildUnder(array $provenance, ?RegisteredModel $current): ?int
    {
        $id = RegisteredModel::query()
            ->where('task', self::TASK)->where('revision', $provenance['revision'])->where('file_hash', $provenance['file_hash'])
            ->where('id', '!=', $current->id ?? 0)
            ->whereIn('id', self::ROWS::query()->select('model_id'))
            ->orderByDesc('id')
            ->value('id');

        return is_int($id) ? $id : null;
    }

    /** @return array{revision: string, file_hash: string}|null */
    private static function manifest(): ?array
    {
        return self::TASK === 'embed' ? ModelProvenance::embed() : ModelProvenance::classify();
    }

    // The workspace row, read after its lock, for a write of the run that holds the lease.
    private function locked(int $workspaceId, string $token): Workspace
    {
        $locked = Workspace::query()->find($workspaceId);

        if ($locked === null) {
            throw new LeaseLost;
        }

        $this->lease::hold($locked, $token);

        return $locked;
    }
}
