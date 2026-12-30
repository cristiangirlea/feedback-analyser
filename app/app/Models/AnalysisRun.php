<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One run of a pipeline stage: its kind, settings, model versions, counts, status and the code
 * it paused with. Never text.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $kind
 * @property array<string, int|string> $settings
 * @property array<string, int|string> $model_versions
 * @property array<string, int> $counts
 * @property string $status
 * @property string|null $reason
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class AnalysisRun extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['kind', 'settings', 'model_versions', 'counts', 'status', 'reason', 'started_at', 'finished_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['settings' => 'array', 'model_versions' => 'array', 'counts' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
