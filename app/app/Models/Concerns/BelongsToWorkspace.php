<?php

namespace App\Models\Concerns;

use App\Exceptions\WorkspaceContextException;
use App\Models\Builders\WorkspaceBuilder;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For every model whose table carries `workspace_id`: reads are scoped to the
 * current workspace, and a row can only be created, changed, deleted or
 * restored inside its own workspace. The workspace of a row never changes.
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope(new WorkspaceScope);

        foreach (['updating', 'deleting', 'restoring'] as $event) {
            static::registerModelEvent($event, function (Model $model): void {
                self::guardExistingRow($model);
            });
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return WorkspaceBuilder<static>
     */
    public function newEloquentBuilder($query): WorkspaceBuilder
    {
        /** @var WorkspaceBuilder<static> $builder */
        $builder = new WorkspaceBuilder($query);

        return $builder;
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * Guarded here and not in an event, so a save with events muted is covered too.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        self::guardNewRow($this);

        return parent::performInsert($query);
    }

    /**
     * A save or delete addresses the row by key and by workspace, so it cannot reach another one's row.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        self::confineToCurrentWorkspace($query);

        return $query;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        parent::setKeysForSelectQuery($query);
        self::confineToCurrentWorkspace($query);

        return $query;
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private static function confineToCurrentWorkspace(Builder $query): void
    {
        $current = app(WorkspaceContext::class)->id();

        if ($current === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where($query->getModel()->qualifyColumn('workspace_id'), $current);
    }

    private static function guardNewRow(Model $model): void
    {
        $current = app(WorkspaceContext::class)->id();

        if ($current === null) {
            throw WorkspaceContextException::missing(class_basename($model));
        }

        $given = $model->getAttribute('workspace_id');

        if ($given !== null && (int) $given !== $current) {
            throw WorkspaceContextException::mismatch(class_basename($model));
        }

        $model->setAttribute('workspace_id', $current);
    }

    private static function guardExistingRow(Model $model): void
    {
        $current = app(WorkspaceContext::class)->id();

        if ($current === null) {
            throw WorkspaceContextException::missing(class_basename($model));
        }

        if ((int) $model->getOriginal('workspace_id') !== $current) {
            throw WorkspaceContextException::mismatch(class_basename($model));
        }

        if ($model->isDirty('workspace_id')) {
            throw WorkspaceContextException::immutable(class_basename($model));
        }
    }
}
