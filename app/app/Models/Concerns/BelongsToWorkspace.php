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
     * New models of this class in one statement, each guarded as its own save guards it: its
     * saving and creating events fire, its workspace is the current one, and exactly its own
     * attributes are written. Ids are not read back. The caller bounds how many go at once.
     *
     * @param  list<static>  $models
     * @return int the rows inserted; a model whose event halts it is left out, as its save would leave it
     */
    public static function insertNew(array $models): int
    {
        $rows = [];

        foreach ($models as $model) {
            if ($model::class !== static::class || $model->exists) {
                throw WorkspaceContextException::bulkInsert(class_basename(static::class));
            }

            if ($model->fireModelEvent('saving') === false || $model->fireModelEvent('creating') === false) {
                continue;
            }

            if ($model->usesTimestamps()) {
                $model->updateTimestamps();
            }

            self::guardNewRow($model);
            $row = $model->getAttributes();
            ksort($row);

            // One statement names one list of columns for every row.
            if ($rows !== [] && array_keys($row) !== array_keys($rows[0])) {
                throw WorkspaceContextException::bulkInsert(class_basename(static::class));
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            return 0;
        }

        // Past the builder's refusal of bulk inserts: each row went through the guard above, and row security still applies.
        static::query()->toBase()->insert($rows);

        return count($rows);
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
