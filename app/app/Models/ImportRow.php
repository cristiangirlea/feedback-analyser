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
 */
class ImportRow extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['import_id', 'line_number', 'dedup_key', 'status', 'reason'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => RowStatus::class, 'reason' => RowReason::class];
    }
}
