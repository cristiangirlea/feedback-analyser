<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sentence or clause of a comment: its place and its masked text.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $comment_id
 * @property int $ordinal
 * @property int $start_offset
 * @property int $end_offset
 * @property string $masked_text
 */
class Segment extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'ordinal', 'start_offset', 'end_offset', 'masked_text'];

    /**
     * @return HasMany<Embedding, $this>
     */
    public function embeddings(): HasMany
    {
        return $this->hasMany(Embedding::class);
    }
}
