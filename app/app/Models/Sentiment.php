<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $comment_id
 * @property int|null $segment_id
 * @property int $model_id
 * @property string $label
 * @property float $score
 * @property bool $derived
 */
class Sentiment extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'segment_id', 'model_id', 'label', 'score', 'derived'];

    /** @param Builder<self> $query */
    #[Scope]
    protected function ofCurrentModel(Builder $query): void
    {
        $query->where('model_id', Workspace::query()->select('sentiment_model_id')->whereKey(app(WorkspaceContext::class)->id()));
    }

    /** @param list<int> $commentIds */
    public static function forgetDerived(array $commentIds): void
    {
        self::query()->whereIn('comment_id', $commentIds)->where('derived', true)->delete();
    }
}
