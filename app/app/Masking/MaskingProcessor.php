<?php

namespace App\Masking;

use App\Enums\ImportStatus;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Imports\ImportFile;
use App\Imports\ImportLifecycle;
use App\Imports\ImportProcessor;
use App\Imports\MappedRow;
use App\Imports\UploadUnavailable;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\MaskSpan;
use App\Models\RegisteredModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The work of the masking job for one parsed import. A run reads a batch of pending rows from
 * the upload by line number, masks each text through the bridge, and stores each answer as a
 * comment with its spans, in one transaction with the row's new status. A row the bridge cannot
 * mask is quarantined with a code. When no row is pending the import is finished and its upload
 * deleted. Nothing of a row's text is written anywhere but, masked, to `comments`.
 */
final readonly class MaskingProcessor
{
    public const string DONE = 'done';

    // The run's time is up with rows still pending; the next run goes on at once.
    public const string MORE = 'more';

    // The bridge is out of reach or full; the next run waits.
    public const string PAUSED = 'paused';

    public function __construct(private ImportFile $file, private ImportLifecycle $lifecycle, private Masker $masker) {}

    /**
     * @param  float  $until  clock time after which no new row is started
     * @param  float  $deadline  clock time by which every wait for the bridge has ended
     * @return array{string, int} the outcome, and for a pause the seconds to wait
     */
    public function run(int $importId, float $until, float $deadline): array
    {
        $import = Import::query()->find($importId);

        if ($import === null || $import->status !== ImportStatus::Parsed) {
            return [self::DONE, 0];
        }

        $pending = ImportRow::query()
            ->where('import_id', $import->id)
            ->where('status', RowStatus::Pending)
            ->orderBy('line_number')
            ->limit(max(1, Config::integer('masking.batch_rows')))
            ->get(['id', 'line_number', 'dedup_key']);

        if ($pending->isEmpty()) {
            $this->lifecycle->finishWhenMasked($import->id);

            return [self::DONE, 0];
        }

        try {
            $rows = $this->file->rows($import, $pending->map(fn (ImportRow $row): int => $row->line_number)->values()->all());
        } catch (UploadUnavailable $e) {
            $this->lifecycle->fail($import->id, $e->reason);

            return [self::DONE, 0];
        }

        foreach ($pending as $row) {
            if (microtime(true) >= $until) {
                return [self::MORE, 0];
            }

            $mapped = $rows[$row->line_number] ?? null;

            if ($mapped === null) {
                // The file no longer reads this line as a good row; there is nothing to mask.
                $this->quarantine($import->id, $row->id, RowReason::MalformedRow);

                continue;
            }

            $outcome = $this->masker->mask($mapped->text, self::keyOf($row), $deadline);

            switch ($outcome->kind) {
                case MaskOutcome::MASKED:
                    $this->store($import, $row->id, $mapped, $outcome);
                    break;
                case MaskOutcome::QUARANTINED:
                    $this->quarantine($import->id, $row->id, $outcome->reason ?? RowReason::MaskFailed);
                    break;
                case MaskOutcome::PAUSED:
                    return $this->pause($import, $outcome);
                default:
                    return [self::MORE, 0];
            }
        }

        if ($this->lifecycle->finishWhenMasked($import->id)) {
            return [self::DONE, 0];
        }

        $left = ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending)->exists();

        return [$left ? self::MORE : self::DONE, 0];
    }

    // The idempotency key of a row at the bridge: its id and part of its keyed hash, so a reused id never meets an old job.
    private static function keyOf(ImportRow $row): string
    {
        return 'fa-mask-'.$row->id.'-'.substr((string) $row->dedup_key, 0, 16);
    }

    /**
     * An import that waits for the bridge. One that has not moved for the hours an upload is
     * kept after a failure fails as stalled, so its upload does not stay for ever.
     *
     * @return array{string, int}
     */
    private function pause(Import $import, MaskOutcome $outcome): array
    {
        $hours = Config::integer('imports.failed_upload_hours');
        $since = $import->updated_at ?? now()->utc();

        if ($since->lessThan(now()->utc()->subHours($hours))) {
            $this->lifecycle->fail($import->id, ImportLifecycle::STALLED);

            return [self::DONE, 0];
        }

        Log::warning('Masking paused.', ['import' => $import->id, 'reason' => $outcome->pauseReason, 'seconds' => $outcome->delaySeconds]);

        return [self::PAUSED, $outcome->delaySeconds];
    }

    /**
     * The comment, its spans and the row's new status, in one transaction under the import's
     * locks. A row another run has stored meanwhile, or an import that has ended or is gone, is
     * left as it is.
     */
    private function store(Import $import, int $rowId, MappedRow $mapped, MaskOutcome $outcome): void
    {
        $models = [];

        // The registry sits above a workspace and is written outside the row's transaction.
        foreach ($outcome->spans as $span) {
            if (str_starts_with($span['source'], 'model:') && ! isset($models[$span['model']])) {
                $models[$span['model']] = RegisteredModel::query()->createOrFirst([
                    'task' => 'redact',
                    'name' => $span['model'],
                    'revision' => Config::string('masking.model_revision'),
                    'file_hash' => Config::string('masking.model_file_hash'),
                ])->id;
            }
        }

        DB::transaction(function () use ($import, $rowId, $mapped, $outcome, $models): void {
            $current = $this->lifecycle->lock($import->id);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return;
            }

            // Two rows of one key are never both pending; a comment of that key from elsewhere makes this one a copy.
            if (Comment::query()->where('dedup_key', $row->dedup_key)->exists()) {
                $row->update(['status' => RowStatus::Duplicate]);
                $current->update(ImportProcessor::counts($current->id));

                return;
            }

            $comment = Comment::query()->create([
                'source_id' => $current->source_id,
                'masked_text' => $outcome->maskedText,
                'external_id' => $mapped->externalId,
                'dedup_key' => $row->dedup_key,
                'commented_at' => $mapped->date === null ? null : Carbon::parse($mapped->date)->utc(),
                'rating' => $mapped->rating,
                'language' => $mapped->language,
                'labels' => json_encode((object) $mapped->labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);

            foreach ($outcome->spans as $span) {
                $byModel = str_starts_with($span['source'], 'model:');

                MaskSpan::query()->create([
                    'comment_id' => $comment->id,
                    'start_offset' => $span['start'],
                    'end_offset' => $span['end'],
                    'label' => $span['label'],
                    'rule' => $byModel ? null : substr($span['source'], strlen('rule:')),
                    'model_id' => $byModel ? $models[$span['model']] : null,
                    'score' => $span['score'],
                ]);
            }

            $row->update(['status' => RowStatus::Stored]);
            // A step forward: an import that waits for the bridge counts its hours from here.
            $current->touch();
        });
    }

    private function quarantine(int $importId, int $rowId, RowReason $reason): void
    {
        DB::transaction(function () use ($importId, $rowId, $reason): void {
            $current = $this->lifecycle->lock($importId);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return;
            }

            $row->update(['status' => RowStatus::Quarantined, 'reason' => $reason]);
            $current->update(ImportProcessor::counts($current->id));
            $current->touch();
        });
    }
}
