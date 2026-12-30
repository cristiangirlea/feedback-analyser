<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $theme_id
 * @property string $week_start
 * @property array<string, int|float|string> $figures
 * @property string $name
 * @property string $status
 */
class Alert extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['theme_id', 'week_start', 'figures'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['figures' => 'array'];
    }
}
