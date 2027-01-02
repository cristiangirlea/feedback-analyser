<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property list<int>|null $comment_ids
 * @property list<int>|null $theme_ids
 */
class AgentRunSource extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['agent_run_id', 'source_id', 'comment_ids', 'theme_ids'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['comment_ids' => 'array', 'theme_ids' => 'array'];
    }
}
