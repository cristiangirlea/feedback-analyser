<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored comment. An import reads its dedup key, and deleting a source removes it; the
 * masking stage writes it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $source_id
 * @property string $dedup_key
 */
class Comment extends Model
{
    use BelongsToWorkspace;
}
