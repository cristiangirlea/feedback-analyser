<?php

namespace App\Models;

use App\Enums\AgentRunStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $theme_id
 * @property int|null $alert_id
 * @property int $started_by
 * @property AgentRunStatus $status
 * @property int $tool_calls
 */
class AgentRun extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['theme_id', 'alert_id', 'started_by', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => AgentRunStatus::class];
    }
}
