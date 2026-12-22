<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A theme: its name (its keywords until it is named), keywords, status, and the centre of its
 * members' vectors with the model they came from. A run that found it is kept beside it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property list<array{term: string, weight: float}> $keywords
 * @property string|null $description
 * @property string $status
 * @property string|null $centre
 * @property int|null $centre_model_id
 * @property string $named_by
 * @property int|null $analysis_run_id
 */
class Theme extends Model
{
    use BelongsToWorkspace;

    public const string PROPOSED = 'proposed';

    public const string ACTIVE = 'active';

    public const string ARCHIVED = 'archived';

    protected $fillable = ['name', 'keywords', 'description', 'status', 'centre', 'centre_model_id', 'named_by', 'analysis_run_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['keywords' => 'array'];
    }
}
