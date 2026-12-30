<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A segment in a theme: one per segment, with its distance from the theme's centre at placement and the run
 * that made it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $segment_id
 * @property int $theme_id
 * @property float|null $distance
 * @property int $analysis_run_id
 */
class ThemeAssignment extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['segment_id', 'theme_id', 'distance', 'analysis_run_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['distance' => 'float'];
    }
}
