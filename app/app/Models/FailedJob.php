<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The record of a job that failed for good: which class, for which workspace, after how many
 * attempts, with which class of exception, and when. Never the payload, the message or the
 * trace, so it sits above a workspace and holds no text of one.
 *
 * @property int $id
 * @property string $job_class
 * @property int|null $job_workspace_id
 * @property int $attempts
 * @property string $exception_class
 * @property Carbon $failed_at
 */
class FailedJob extends Model
{
    public $timestamps = false;

    protected $fillable = ['job_class', 'job_workspace_id', 'attempts', 'exception_class', 'failed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'failed_at' => 'datetime',
        ];
    }
}
