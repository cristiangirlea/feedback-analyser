<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class AgentRunSource extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['agent_run_id', 'source_id'];
}
