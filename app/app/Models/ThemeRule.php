<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's edit as a rule that every grouping run obeys: these segments share a theme
 * (`must_link`), these lists of segments never share one (`cannot_link`), or these segments
 * belong to that theme (`items_in_theme`). Segment ids only.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $kind
 * @property int|null $theme_id
 * @property list<list<int>> $groups
 */
class ThemeRule extends Model
{
    use BelongsToWorkspace;

    public const string MUST_LINK = 'must_link';

    public const string CANNOT_LINK = 'cannot_link';

    public const string ITEMS_IN_THEME = 'items_in_theme';

    // How a rule is named to the analyst, and read back from its answer.
    public const string PREFIX = 'rule-';

    protected $fillable = ['kind', 'theme_id', 'groups'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['groups' => 'array'];
    }

    /**
     * Every segment the rule names.
     *
     * @return list<int>
     */
    public function segmentIds(): array
    {
        return array_values(array_unique(array_merge(...$this->groups)));
    }
}
