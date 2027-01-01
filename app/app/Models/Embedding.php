<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One vector of a segment, or of a comment's window, with the model that made it. The embedding
 * stage writes them. Anything that reads vectors reads them through ofCurrentModel() or, for Ask,
 * the view comment_vectors, so it never meets the vectors of two models at once.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $comment_id
 * @property int|null $segment_id
 * @property int $window_ordinal
 * @property int|null $window_chars
 * @property int $model_id
 * @property string $embedding
 */
class Embedding extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'segment_id', 'window_ordinal', 'window_chars', 'model_id', 'embedding'];

    /**
     * The vectors of the workspace's current embedding model only; none while it has none.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofCurrentModel(Builder $query): void
    {
        $query->where('model_id', Workspace::query()->select('embedding_model_id')->whereKey(app(WorkspaceContext::class)->id()));
    }
}
