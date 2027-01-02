<?php

namespace App\Models;

use App\Enums\ImportStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * One uploaded file of a source. The counts are taken from its rows; nothing here is content.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $source_id
 * @property string $file_hash
 * @property bool $comments_expired
 * @property int $rows_read
 * @property int $rows_new
 * @property int $rows_duplicate
 * @property int $rows_rejected
 * @property ImportStatus $status
 * @property array<string, mixed>|null $report
 * @property bool $has_header
 * @property int $resume_offset
 * @property int $resume_line
 * @property string|null $stored_name
 * @property string|null $format
 * @property int|null $size_bytes
 * @property array<string, mixed>|null $column_mapping
 * @property Carbon|null $queued_at
 * @property Carbon|null $finished_at
 * @property string|null $mask_lease the token of the masking run that holds the import
 * @property string|null $mask_lease_until
 * @property string|null $mask_paused_until
 * @property string|null $mask_hold_id a new id for each hold, so an action meant for an earlier one is refused
 * @property int|null $mask_held_line the line of the row that holds the import until a maintainer acts
 * @property string|null $mask_held_reason
 * @property Carbon|null $mask_held_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Import extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'source_id', 'file_hash', 'rows_read', 'rows_new', 'rows_duplicate', 'rows_rejected', 'status', 'report',
        'stored_name', 'format', 'size_bytes', 'has_header', 'column_mapping', 'resume_offset', 'resume_line', 'queued_at', 'finished_at',
        'mask_hold_id', 'mask_held_line', 'mask_held_reason', 'mask_held_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportStatus::class,
            'has_header' => 'boolean',
            'comments_expired' => 'boolean',
            'report' => 'array',
            'column_mapping' => 'array',
            'queued_at' => 'datetime',
            'finished_at' => 'datetime',
            'mask_held_line' => 'integer',
            'mask_held_at' => 'datetime',
        ];
    }

    // Masking waits for a maintainer to skip or resume the row named by the hold.
    public function isHeld(): bool
    {
        return $this->mask_held_line !== null;
    }

    // When a hold nobody acts on fails the import: the hours an upload is kept after a failure from its start.
    public function holdEndsAt(): ?Carbon
    {
        return $this->isHeld() && $this->mask_held_at !== null
            ? $this->mask_held_at->copy()->utc()->addHours(Config::integer('imports.failed_upload_hours'))
            : null;
    }

    public function holdRanOut(): bool
    {
        return $this->holdEndsAt()?->lte(now()->utc()) ?? false;
    }
}
