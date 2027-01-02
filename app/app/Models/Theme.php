<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A theme: its name (its keywords until it is named), keywords, status, and the centre of its
 * members' vectors with the model they came from. A run that found it is kept beside it.
 *
 * @property list<int>|null $naming_segment_ids
 * @property list<int> $keyword_segment_ids
 * @property list<int> $departed_source_ids
 * @property int $version
 * @property int $naming_failures
 * @property bool $model_named
 * @property int|null $merged_into_id
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property list<array{term: string, weight: float}> $keywords
 * @property string|null $description
 * @property string $status
 * @property string|null $centre
 * @property int|null $centre_model_id
 * @property int $member_count
 * @property string $named_by
 * @property int|null $analysis_run_id
 */
class Theme extends Model
{
    use BelongsToWorkspace;

    public const string PROPOSED = 'proposed';

    public const string ACTIVE = 'active';

    public const string ARCHIVED = 'archived';

    public const string MERGED = 'merged';

    public const array OPEN = [self::ACTIVE, self::PROPOSED];

    protected $fillable = ['name', 'keywords', 'description', 'status', 'centre', 'centre_model_id', 'member_count', 'named_by', 'analysis_run_id', 'model_named', 'naming_failures', 'merged_into_id'];

    public function hasModelName(): bool
    {
        return $this->named_by === 'model' && ($this->model_named || $this->name !== self::nameFrom($this->keywords));
    }

    /**
     * @param  list<array{term: string, weight: float}>  $keywords
     * @return list<string>
     */
    public static function nameTerms(array $keywords): array
    {
        return array_column(array_slice($keywords, 0, 3), 'term');
    }

    /** @param list<array{term: string, weight: float}> $keywords */
    public static function nameFrom(array $keywords): string
    {
        $terms = self::nameTerms($keywords);

        return $terms === [] ? 'Unnamed theme' : implode(', ', $terms);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['keywords' => 'array', 'departed_source_ids' => 'array', 'keyword_segment_ids' => 'array', 'naming_segment_ids' => 'array'];
    }
}
