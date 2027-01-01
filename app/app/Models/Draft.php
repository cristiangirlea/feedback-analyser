<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $revision
 * @property Carbon|null $reviewed_at
 * @property int $agent_run_id
 * @property string $text
 * @property string $type
 * @property string $status
 * @property int|null $reviewer_id
 * @property array<string, mixed> $brief
 * @property list<int> $evidence_ids
 */
class Draft extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['agent_run_id', 'type', 'text', 'evidence_ids', 'brief', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'brief' => 'array', 'evidence_ids' => 'array'];
    }
}
