<?php

namespace App\Models;

use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of an upload: where it was, its keyed hash and what became of it. Never its content.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $import_id
 * @property int $line_number
 * @property string|null $dedup_key
 * @property RowStatus $status
 * @property RowReason|null $reason
 * @property int $mask_faults masking jobs of the row that ended without an answer, counted against it
 * @property string|null $mask_fault_at when the last of them ended
 * @property int $mask_attempts masking jobs of the row sent to the bridge: the next job's key is the next number
 * @property string $mask_jobs the row's batches as a PostgreSQL array: the job of one in flight, or the spans of one done (RowSubmissions)
 * @property int $mask_retry_from the count of those at which the retries begin again after a resume
 * @property bool $mask_skipped quarantined by a maintainer while it held its import
 */
class ImportRow extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['import_id', 'line_number', 'dedup_key', 'status', 'reason', 'mask_faults', 'mask_fault_at', 'mask_attempts', 'mask_jobs', 'mask_retry_from', 'mask_skipped'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => RowStatus::class, 'reason' => RowReason::class, 'mask_faults' => 'integer', 'mask_attempts' => 'integer', 'mask_retry_from' => 'integer', 'mask_skipped' => 'boolean'];
    }
}
