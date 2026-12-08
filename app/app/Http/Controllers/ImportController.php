<?php

namespace App\Http\Controllers;

use App\Enums\ImportStatus;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Http\Present;
use App\Imports\ColumnMapping;
use App\Imports\DedupKeys;
use App\Imports\FileFingerprint;
use App\Imports\HoldChanged;
use App\Imports\ImportFile;
use App\Imports\ImportHold;
use App\Imports\ImportLifecycle;
use App\Imports\ImportNotHeld;
use App\Imports\Preview;
use App\Imports\Uploads;
use App\Imports\UploadUnavailable;
use App\Jobs\ImportFileJob;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Source;
use App\Support\Audit;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class ImportController extends Controller
{
    /** @var array<string, list<RowStatus>> which rows each count of the report is made of */
    private const array SHOWN = [
        'read' => [RowStatus::Pending, RowStatus::Stored, RowStatus::Duplicate, RowStatus::Quarantined],
        'new' => [RowStatus::Pending, RowStatus::Stored],
        'duplicate' => [RowStatus::Duplicate],
        'rejected' => [RowStatus::Quarantined],
    ];

    /** @var array<string, string> why a file is refused, by code; none of these repeats anything from the file */
    private const array REFUSALS = [
        'not_text' => 'The file is not a CSV or JSON text file.',
        UploadUnavailable::NO_COLUMNS => 'The first row of the file does not name its columns: a name is missing or is there twice.',
        UploadUnavailable::TOO_MANY_COLUMNS => 'The file has more columns than a file may have.',
        UploadUnavailable::NAME_INVALID => 'A column name is longer than 64 characters or holds a control character. If the first row is not column names, say so with the upload.',
        UploadUnavailable::INVALID_JSON => 'The file is not a JSON array of objects.',
        UploadUnavailable::DELIMITER_UNCLEAR => 'The file can be split into columns in more than one way. Use one delimiter, and quote the cells that hold it.',
    ];

    public function __construct(private readonly Uploads $uploads) {}

    public function index(Request $request, string $workspace, string $source): JsonResponse
    {
        $this->source($source);
        Gate::authorize('view', $this->currentWorkspace());

        return $this->page($request, Import::query()->where('source_id', (int) $source), 'id', Present::import(...));
    }

    // The report of one import: its status and its counts, which are taken from its rows.
    public function show(string $workspace, string $import): JsonResponse
    {
        $found = $this->find($import);
        Gate::authorize('view', $this->currentWorkspace());

        return response()->json(['data' => Present::import($found)]);
    }

    /**
     * One CSV or JSON file for a source, and whether its first row names the columns (it does
     * unless `has_header` says no). The file waits on the private disk under a random name; the
     * same file sent to the same source again is answered with the earlier import. The name the
     * client gave the file is not read.
     */
    public function store(Request $request, string $workspace, string $source): JsonResponse
    {
        // A source of another workspace is missing whatever the caller's role; then, before the
        // file is looked at, someone who may not import costs no reading and no disk.
        $this->source($source);
        Gate::authorize('manageSources', $this->currentWorkspace());

        if (! DedupKeys::isConfigured()) {
            throw new ServiceUnavailableHttpException(null, 'Imports are not set up on this installation.');
        }

        $file = $this->uploadedFile($request);
        $path = (string) $file->getRealPath();
        $format = Uploads::sniff($path);
        // Only a CSV file has a first row to speak of; for the others the word about it changes nothing.
        $hasHeader = $format !== Uploads::FORMAT_CSV || $request->boolean('has_header', true);
        $refusal = $format === null ? 'not_text' : ImportFile::refusalOf($path, $format, $hasHeader);

        if ($refusal !== null) {
            self::refuse($refusal);
        }

        $workspaceId = (int) $this->context()->id();
        // The fingerprint covers the word about the first row: the same bytes read the other way are another file.
        $fingerprint = FileFingerprint::of($workspaceId, (int) $source, $hasHeader, $path);
        $otherWay = FileFingerprint::of($workspaceId, (int) $source, ! $hasHeader, $path);
        $earlier = $this->earlier((int) $source, $fingerprint);

        if ($earlier !== null) {
            return response()->json(['data' => Present::import($earlier)]);
        }

        $storedName = $this->uploads->keep($workspaceId, $path);

        try {
            [$import, $created] = DB::transaction(function () use ($request, $source, $fingerprint, $otherWay, $storedName, $format, $hasHeader, $file): array {
                $this->lockForWrite($request);
                $found = Source::query()->lockForUpdate()->find((int) $source);

                if ($found === null) {
                    throw new NotFoundHttpException;
                }

                Gate::authorize('manageSources', $this->currentWorkspace());

                // Asked again under the lock: two uploads of one file at once make one import.
                $earlier = $this->earlier($found->id, $fingerprint);

                if ($earlier !== null) {
                    return [$earlier, false];
                }

                $this->putAside($request, $found->id, $otherWay);

                $import = Import::query()->create([
                    'source_id' => $found->id,
                    'file_hash' => $fingerprint,
                    'status' => ImportStatus::Uploaded,
                    'stored_name' => $storedName,
                    'format' => $format,
                    'size_bytes' => $file->getSize(),
                    'has_header' => $hasHeader,
                ]);
                Audit::record(Audit::IMPORT_CREATED, Audit::SUBJECT_IMPORT, $import->id, $this->user($request)->id);

                return [$import, true];
            });
        } catch (Throwable $e) {
            $this->uploads->delete($workspaceId, $storedName);

            throw $e;
        }

        if (! $created) {
            $this->uploads->delete($workspaceId, $storedName);
        }

        return response()->json(['data' => Present::import($import->refresh())], $created ? 201 : 200);
    }

    /**
     * The same file was uploaded before with the other word about its first row, and never
     * started: that upload was a mistake being corrected. Its row goes, and its file with it,
     * so nothing of the names its preview showed is kept. One that was started stays.
     */
    private function putAside(Request $request, int $sourceId, string $fingerprint): void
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
        Audit::record(Audit::IMPORT_REPLACED, Audit::SUBJECT_IMPORT, $mistaken->id, $this->user($request)->id);

        if ($storedName !== null) {
            DB::afterCommit(fn () => $this->uploads->delete($workspaceId, $storedName));
        }
    }

    // Column names, and the kind and rough length of the first records' cells. Never a value.
    public function preview(Preview $preview, string $workspace, string $import): JsonResponse
    {
        $found = $this->find($import);
        Gate::authorize('manageSources', $this->currentWorkspace());

        return response()->json(['data' => $this->previewOf($preview, $found)]);
    }

    /**
     * Starts the import with the mapping given, or with the one saved on the source. The mapping
     * is saved on the source for the next file.
     */
    public function start(Request $request, Preview $preview, string $workspace, string $import): JsonResponse
    {
        $uploaded = $this->find($import);
        Gate::authorize('manageSources', $this->currentWorkspace());

        $data = $this->validateBody($request, ['column_mapping' => ['sometimes', 'nullable', 'array']]);
        $given = isset($data['column_mapping']) ? ColumnMapping::from($data['column_mapping']) : null;
        $described = $this->previewOf($preview, $uploaded);

        $started = DB::transaction(function () use ($request, $uploaded, $given, $described): Import {
            // The workspace, then the source, then the import, as everywhere.
            $this->lockForWrite($request);
            $source = Source::query()->lockForUpdate()->find($uploaded->source_id);
            $found = $source === null ? null : Import::query()->lockForUpdate()->find($uploaded->id);

            if ($source === null || $found === null) {
                throw new NotFoundHttpException;
            }

            Gate::authorize('manageSources', $this->currentWorkspace());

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
            Audit::record(Audit::IMPORT_STARTED, Audit::SUBJECT_IMPORT, $found->id, $this->user($request)->id);

            // Queued with the same transaction: the job exists exactly when the import is queued.
            ImportFileJob::dispatch($found->workspace_id, $found->id);

            return $found;
        });

        return response()->json(['data' => Present::import($started->refresh())], 202);
    }

    // Quarantines the row that holds the import's masking, which then goes on with the next rows.
    public function skip(Request $request, ImportHold $hold, string $workspace, string $import): JsonResponse
    {
        return $this->actOnHold($request, $import, fn (int $id, string $holdId, int $userId): ?Import => $hold->skip($id, $holdId, $userId));
    }

    // Tries the row that holds the import's masking again, with a fresh count of retries.
    public function resume(Request $request, ImportHold $hold, string $workspace, string $import): JsonResponse
    {
        return $this->actOnHold($request, $import, fn (int $id, string $holdId, int $userId): ?Import => $hold->resume($id, $holdId, $userId));
    }

    /**
     * Each action names the hold it was meant for, as the report gave it. One past the hold's
     * deadline fails the import, which is committed before the refusal.
     *
     * @param  Closure(int, string, int): ?Import  $act
     */
    private function actOnHold(Request $request, string $import, Closure $act): JsonResponse
    {
        $found = $this->find($import);
        Gate::authorize('manageSources', $this->currentWorkspace());
        $holdId = strtolower((string) $this->validateBody($request, ['hold' => ['required', 'string', 'uuid']])['hold']);

        try {
            $acted = DB::transaction(function () use ($request, $found, $act, $holdId): ?Import {
                $this->lockForWrite($request);
                Gate::authorize('manageSources', $this->currentWorkspace());

                return $act($found->id, $holdId, $this->user($request)->id);
            });
        } catch (ImportNotHeld) {
            throw new HttpResponseException(response()->json(['message' => 'Masking does not hold this import.', 'reason' => ImportNotHeld::CODE], 409));
        } catch (HoldChanged) {
            throw new HttpResponseException(response()->json(['message' => 'The import is held at another row now. Look at it again before you act.', 'reason' => HoldChanged::CODE], 409));
        }

        if ($acted === null) {
            throw new NotFoundHttpException;
        }

        if ($acted->status === ImportStatus::Failed) {
            throw new HttpResponseException(response()->json(['message' => 'Nobody acted on the hold in time, so the import has failed.', 'reason' => ImportLifecycle::HELD_UNRESOLVED], 409));
        }

        return response()->json(['data' => Present::import($acted->refresh())]);
    }

    /**
     * The rows behind one count of the report, the bad rows unless another is asked for, as
     * line, status and reason code. The total and the list come from one filter and one statement.
     */
    public function rows(Request $request, string $workspace, string $import): JsonResponse
    {
        $found = $this->find($import);
        Gate::authorize('view', $this->currentWorkspace());

        $filter = Validator::make($request->query(), [
            'show' => ['sometimes', Rule::in(array_keys(self::SHOWN))],
            'reason' => ['sometimes', Rule::enum(RowReason::class)],
        ])->validate();
        $statuses = self::SHOWN[$filter['show'] ?? 'rejected'];

        $rows = fn () => ImportRow::query()
            ->where('import_id', $found->id)
            ->whereIn('status', $statuses)
            ->when(isset($filter['reason']), fn ($query) => $query->where('reason', $filter['reason']));

        return $this->page(
            $request,
            $rows(),
            'line_number',
            fn (ImportRow $row): array => ['line' => $row->line_number, 'status' => $row->status->value, 'reason' => $row->reason?->value, 'skipped' => $row->mask_skipped],
            counted: $rows(),
        );
    }

    private function find(string $id): Import
    {
        $import = Import::query()->find((int) $id);

        if ($import === null) {
            throw new NotFoundHttpException;
        }

        return $import;
    }

    private function source(string $id): Source
    {
        $source = Source::query()->find((int) $id);

        if ($source === null) {
            throw new NotFoundHttpException;
        }

        return $source;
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
     * @return array{format: string|null, has_header: bool, records_read: int, columns: list<array{name: string, personal: bool, free_text: bool}>, rows: list<array<string, mixed>>}
     */
    private function previewOf(Preview $preview, Import $import): array
    {
        try {
            return $preview->of($import);
        } catch (UploadUnavailable $e) {
            if ($e->reason === UploadUnavailable::NO_UPLOAD) {
                throw new ConflictHttpException('The uploaded file is no longer kept.');
            }

            self::refuse($e->reason);
        }
    }

    private function uploadedFile(Request $request): UploadedFile
    {
        $maxKilobytes = (int) floor(Config::integer('imports.max_file_bytes') / 1024);

        Validator::make($request->allFiles(), ['file' => ['required', 'file', 'max:'.$maxKilobytes]])->validate();

        /** @var UploadedFile $file */
        $file = $request->file('file');

        return $file;
    }

    // A field error for the file, with the code of the reason beside it.
    private static function refuse(string $reason): never
    {
        $message = self::REFUSALS[$reason] ?? 'The file cannot be read.';

        throw new HttpResponseException(response()->json(['message' => $message, 'errors' => ['file' => [$message]], 'reason' => $reason], 422));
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
