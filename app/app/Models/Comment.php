<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A stored comment: masked text only. The masking stage writes it; an import reads its dedup
 * key, and deleting a source removes it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $source_id
 * @property string $masked_text
 * @property string|null $external_id
 * @property string $dedup_key
 * @property Carbon|null $commented_at
 * @property int|null $rating
 * @property string|null $language
 * @property string $labels JSON object of label column to value
 */
class Comment extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['source_id', 'masked_text', 'external_id', 'dedup_key', 'commented_at', 'rating', 'language', 'labels'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['commented_at' => 'datetime'];
    }
}
