<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where comments come from, with the column mapping saved for its files.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property array<string, mixed> $column_mapping
 * @property bool $demo set by the demo seed alone; no request can set it
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Source extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['name', 'column_mapping'];

    protected $attributes = ['column_mapping' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['column_mapping' => 'array', 'demo' => 'boolean'];
    }
}
