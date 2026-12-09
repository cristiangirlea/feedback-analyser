<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Jobs\ImportFileJob;
use App\Models\Import;
use App\Models\Source;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * How a file becomes an import, and how an import is started: the one path for the upload
 * endpoint and for any other caller. Each caller passes its locks, taken first inside the
 * transaction, and its check of who may import, run once the source or import is found under
 * them: a missing one answers before a refusal, as it always has.
 */
final class ImportIntake
{
    public function __construct(private readonly Uploads $uploads) {}

    public static function ensureConfigured(): void
    {
        if (! DedupKeys::isConfigured()) {
            throw new ServiceUnavailableHttpException(null, 'Imports are not set up on this installation.');
        }
    }

    /**
     * A file for a source, and whether its first row names the columns. The file is looked at,
     * fingerprinted and kept on the private disk under a random name; the same file sent to the
     * same source again gives the earlier import, and nothing is kept.
     *
     * @param  Closure(): void  $lock  the caller's locks, first in the transaction
     * @param  Closure(): void  $authorize  the caller's check of who may import, once the source is found
     * @return array{Import, bool} the import, and whether it is new
     *
     * @throws UploadUnavailable when the file is refused, with the reason's code
     */
    public function receive(int $sourceId, string $path, bool $hasHeaderAsked, Closure $lock, Closure $authorize, int $userId): array
    {
        self::ensureConfigured();

        if ((int) filesize($path) > Config::integer('imports.max_file_bytes')) {
            throw new UploadUnavailable(UploadUnavailable::TOO_LARGE);
        }

        $format = Uploads::sniff($path);
        // Only a CSV file has a first row to speak of; for the others the word about it changes nothing.
        $hasHeader = $format !== Uploads::FORMAT_CSV || $hasHeaderAsked;
        $refusal = $format === null ? UploadUnavailable::NOT_TEXT : ImportFile::refusalOf($path, $format, $hasHeader);

        if ($refusal !== null) {
            throw new UploadUnavailable($refusal);
        }

        $workspaceId = app(WorkspaceContext::class)->id();

        if ($workspaceId === null) {
            throw new NotFoundHttpException;
        }

        // The fingerprint covers the word about the first row: the same bytes read the other way are another file.
        $fingerprint = FileFingerprint::of($workspaceId, $sourceId, $hasHeader, $path);
        $otherWay = FileFingerprint::of($workspaceId, $sourceId, ! $hasHeader, $path);
        $earlier = $this->earlier($sourceId, $fingerprint);

        if ($earlier !== null) {
            return [$earlier, false];
        }

        $storedName = $this->uploads->keep($workspaceId, $path);
        $size = (int) filesize($path);

        try {
            [$import, $created] = DB::transaction(function () use ($lock, $authorize, $sourceId, $fingerprint, $otherWay, $storedName, $format, $hasHeader, $size, $userId): array {
                $lock();
                $found = Source::query()->lockForUpdate()->find($sourceId);

                if ($found === null) {
                    throw new NotFoundHttpException;
                }

                $authorize();

                // Asked again under the lock: two uploads of one file at once make one import.
                $earlier = $this->earlier($found->id, $fingerprint);

                if ($earlier !== null) {
                    return [$earlier, false];
                }

                $this->putAside($found->id, $otherWay, $userId);

                $import = Import::query()->create([
                    'source_id' => $found->id,
                    'file_hash' => $fingerprint,
                    'status' => ImportStatus::Uploaded,
                    'stored_name' => $storedName,
                    'format' => $format,
                    'size_bytes' => $size,
                    'has_header' => $hasHeader,
                ]);
                Audit::record(Audit::IMPORT_CREATED, Audit::SUBJECT_IMPORT, $import->id, $userId);

                return [$import, true];
            });
        } catch (Throwable $e) {
            $this->uploads->delete($workspaceId, $storedName);

            throw $e;
        }

        if (! $created) {
            $this->uploads->delete($workspaceId, $storedName);
        }

        return [$import->refresh(), $created];
    }

    /**
     * Starts an uploaded import with the mapping given, or with the one saved on the source, and
     * saves the mapping on the source for the next file. The job is queued in the same transaction.
     *
     * @param  array{format: string|null, has_header: bool, records_read: int, columns: list<array{name: string, personal: bool, free_text: bool}>, rows: list<array<string, mixed>>}  $described  the preview of the import's file
     * @param  Closure(): void  $lock  the caller's locks, first in the transaction
     * @param  Closure(): void  $authorize  the caller's check of who may import, once the import is found
     */
    public function start(Import $uploaded, ?ColumnMapping $given, array $described, Closure $lock, Closure $authorize, int $userId): Import
    {
        return DB::transaction(function () use ($uploaded, $given, $described, $lock, $authorize, $userId): Import {
            // The workspace, then the source, then the import, as everywhere.
            $lock();
            $source = Source::query()->lockForUpdate()->find($uploaded->source_id);
            $found = $source === null ? null : Import::query()->lockForUpdate()->find($uploaded->id);

            if ($source === null || $found === null) {
                throw new NotFoundHttpException;
            }

            $authorize();

            if ($found->status !== ImportStatus::Uploaded) {
                throw new ConflictHttpException('This import was started before.');
            }

            $mapping = $given ?? ColumnMapping::saved($source->column_mapping);

            if ($mapping === null) {
                throw ValidationException::withMessages(['column_mapping' => ['Choose which column holds the comment text.']]);
            }

            self::checkAgainstFile($mapping, $described);

            $source->update(['column_mapping' => $mapping->toArray()]);
            $found->update(['column_mapping' => $mapping->toArray(), 'status' => ImportStatus::Queued, 'queued_at' => now()->utc()]);
            Audit::record(Audit::IMPORT_STARTED, Audit::SUBJECT_IMPORT, $found->id, $userId);

            // Queued with the same transaction: the job exists exactly when the import is queued.
            ImportFileJob::dispatch($found->workspace_id, $found->id);

            return $found;
        })->refresh();
    }

    /**
     * The same file was uploaded before with the other word about its first row, and never
     * started: that upload was a mistake being corrected. Its row goes, and its file with it,
     * so nothing of the names its preview showed is kept. One that was started stays.
     */
    private function putAside(int $sourceId, string $fingerprint, int $userId): void
    {
        $mistaken = Import::query()
            ->where('source_id', $sourceId)
            ->where('file_hash', $fingerprint)
            ->where('status', ImportStatus::Uploaded)
            ->lockForUpdate()
            ->first();

        if ($mistaken === null) {
            return;
        }

        $workspaceId = $mistaken->workspace_id;
        $storedName = $mistaken->stored_name;
        $mistaken->delete();
        Audit::record(Audit::IMPORT_REPLACED, Audit::SUBJECT_IMPORT, $mistaken->id, $userId);

        if ($storedName !== null) {
            DB::afterCommit(fn () => $this->uploads->delete($workspaceId, $storedName));
        }
    }

    // An import of the same file to the same source that did not fail.
    private function earlier(int $sourceId, string $fingerprint): ?Import
    {
        return Import::query()
            ->where('source_id', $sourceId)
            ->where('file_hash', $fingerprint)
            ->where('status', '!=', ImportStatus::Failed)
            ->first();
    }

    /**
     * A mapped column must be one the file has, and a column stored without masking must not
     * look like personal data or free text.
     *
     * @param  array{format: string|null, has_header: bool, records_read: int, columns: list<array{name: string, personal: bool, free_text: bool}>, rows: list<array<string, mixed>>}  $described
     */
    private static function checkAgainstFile(ColumnMapping $mapping, array $described): void
    {
        $columns = array_column($described['columns'], null, 'name');
        // A JSON key can be missing from the first records, so only the text column must be seen
        // there; and a file with no record at all, such as an empty array, has nothing to check.
        $mustExist = match (true) {
            $described['format'] === Uploads::FORMAT_CSV => $mapping->columns(),
            $columns === [] => [],
            default => [$mapping->text],
        };
        $errors = [];

        if (array_diff($mustExist, array_keys($columns)) !== []) {
            $errors['column_mapping'][] = 'A chosen column is not in the file.';
        }

        foreach ($mapping->storedUnmasked() as $field => $chosen) {
            foreach ($chosen as $column) {
                $seen = $columns[$column] ?? null;

                if ($seen !== null && ($seen['personal'] || $seen['free_text'])) {
                    $errors["column_mapping.{$field}"] = ['A column chosen here looks like personal data or free text, and would be stored unmasked.'];
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
