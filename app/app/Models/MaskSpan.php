<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * One masked part of a comment. Offsets are in characters (Unicode code points) of the
 * original text, which is not stored, with the end excluded; found by a rule or by a model,
 * never both. Which rule or model found it, and its score, stay in the application.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $comment_id
 * @property int $start_offset
 * @property int $end_offset
 * @property string $label
 * @property string|null $rule
 * @property int|null $model_id
 * @property float|null $score
 */
class MaskSpan extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'start_offset', 'end_offset', 'label', 'rule', 'model_id', 'score'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['start_offset' => 'integer', 'end_offset' => 'integer', 'score' => 'float'];
    }
}
