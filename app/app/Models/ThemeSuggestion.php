<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A merge of two themes or a split of one that a run suggests, for a person to decide; nothing
 * applies it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $analysis_run_id
 * @property string $kind
 * @property int $theme_id
 * @property int|null $other_theme_id
 * @property float|null $distance
 * @property list<list<int>>|null $parts
 */
class ThemeSuggestion extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['analysis_run_id', 'kind', 'theme_id', 'other_theme_id', 'distance', 'parts'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['parts' => 'array', 'distance' => 'float'];
    }
}
