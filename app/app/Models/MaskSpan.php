<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * One masked part of a comment, found by a rule or by a model, never both. Offsets are in
 * characters (Unicode code points) with the end excluded: the masked pair places its label in
 * the comment's masked text; the original pair places the value in the original text, which is
 * not stored, and only masking reads it. Which rule or model found it, and its score, stay in
 * the application.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $comment_id
 * @property int $original_start
 * @property int $original_end
 * @property int $masked_start
 * @property int $masked_end
 * @property string $label
 * @property string|null $rule
 * @property int|null $model_id
 * @property float|null $score
 */
class MaskSpan extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'original_start', 'original_end', 'masked_start', 'masked_end', 'label', 'rule', 'model_id', 'score'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['original_start' => 'integer', 'original_end' => 'integer', 'masked_start' => 'integer', 'masked_end' => 'integer', 'score' => 'float'];
    }
}
