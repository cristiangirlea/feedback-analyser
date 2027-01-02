<?php

namespace App\Models;

use App\Enums\AgentRunStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $theme_id
 * @property int|null $alert_id
 * @property int $started_by
 * @property string $starter_name
 * @property string $theme_name
 * @property string $theme_status
 * @property string|null $alert_week
 * @property int|null $reviewer_id
 * @property string|null $reviewer_name
 * @property AgentRunStatus $status
 * @property bool $tracks_theme_reads
 * @property int $tool_calls
 * @property string|null $reason
 * @property string|null $analyst_job
 * @property string|null $decision
 * @property int $continuations
 * @property Carbon|null $deadline
 * @property Carbon|null $next_check
 * @property Carbon|null $created_at
 * @property Carbon|null $started_at
 */
class AgentRun extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['theme_id', 'alert_id', 'started_by', 'status'];

    public function expired(): bool
    {
        return $this->started_at?->copy()->addSeconds(Config::integer('agent.max_age_seconds'))->isPast() ?? false;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => AgentRunStatus::class, 'deadline' => 'datetime', 'next_check' => 'datetime', 'started_at' => 'datetime'];
    }
}
