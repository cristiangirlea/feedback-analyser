<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stored comment: masked text only. An import reads its dedup key, deleting a source removes
 * it, and the masking stage writes it. The search vector is filled by the database from the
 * masked text, so it is never written here.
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
 * @property array<string, string> $labels
 * @property Carbon|null $created_at
 */
class Comment extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['source_id', 'masked_text', 'external_id', 'dedup_key', 'commented_at', 'rating', 'language', 'labels'];

    // The vector is the database's to fill, and no answer needs it.
    protected $hidden = ['search_vector'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['commented_at' => 'datetime', 'rating' => 'integer', 'labels' => 'array'];
    }

    /**
     * @return HasMany<MaskSpan, $this>
     */
    public function spans(): HasMany
    {
        return $this->hasMany(MaskSpan::class)->orderBy('start_offset')->orderBy('end_offset')->orderBy('id');
    }
}
