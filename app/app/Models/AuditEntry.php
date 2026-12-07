<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who did what, as ids and action codes. The application can add and read rows, nothing else.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property Carbon|null $created_at
 */
class AuditEntry extends Model
{
    use BelongsToWorkspace;

    public const null UPDATED_AT = null;

    protected $table = 'audit_log';

    protected $fillable = ['user_id', 'action', 'subject_type', 'subject_id'];
}
