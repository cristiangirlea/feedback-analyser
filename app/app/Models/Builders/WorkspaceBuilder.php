<?php

namespace App\Models\Builders;

use App\Exceptions\WorkspaceContextException;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;

/**
 * The query builder of every workspace-scoped model. Every write it can run is confined to the
 * current workspace here, whatever scopes the query carries and whether or not model events
 * fire; a write that would move a row to another workspace, or go around the model, is refused.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class WorkspaceBuilder extends Builder
{
    /** @return LazyCollection<int, \stdClass> */
    public function plainRows(): LazyCollection
    {
        return $this->toBase()->cursor();
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function update(array $values): int
    {
        $this->refuseWorkspaceColumn(array_keys($values));
        $this->confineToCurrentWorkspace();

        return parent::update($values);
    }

    public function delete(): mixed
    {
        $this->confineToCurrentWorkspace();

        return parent::delete();
    }

    // The framework runs this one on the bare query, without any scope.
    public function forceDelete(): mixed
    {
        $this->confineToCurrentWorkspace();

        return parent::forceDelete();
    }

    /**
     * @param  string|Expression  $column
     * @param  float|int  $amount
     * @param  array<array-key, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->refuseWorkspaceColumn([$column, ...array_keys($extra)]);
        $this->confineToCurrentWorkspace();

        return parent::increment($column, $amount, $extra);
    }

    /**
     * @param  string|Expression  $column
     * @param  float|int  $amount
     * @param  array<array-key, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->refuseWorkspaceColumn([$column, ...array_keys($extra)]);
        $this->confineToCurrentWorkspace();

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->refuseWorkspaceColumn([...array_keys($columns), ...array_keys($extra)]);
        $this->confineToCurrentWorkspace();

        return $this->toBase()->incrementEach($columns, $extra);
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->refuseWorkspaceColumn([...array_keys($columns), ...array_keys($extra)]);
        $this->confineToCurrentWorkspace();

        return $this->toBase()->decrementEach($columns, $extra);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insert(array $values): bool
    {
        $this->refuseUnlessOwnRow($values);

        return $this->query->insert($values);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insertGetId(array $values, ?string $sequence = null): int|string
    {
        $this->refuseUnlessOwnRow($values);

        return $this->query->insertGetId($values, $sequence);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insertOrIgnore(array $values): int
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    /**
     * @param  array<array-key, mixed>  $columns
     */
    public function insertUsing(array $columns, mixed $query): int
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    /**
     * @param  array<array-key, mixed>  $columns
     */
    public function insertOrIgnoreUsing(array $columns, mixed $query): int
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<array-key, mixed>|string  $uniqueBy
     * @param  array<array-key, mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @param  array<array-key, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, $values = []): bool
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function updateFrom(array $values): int
    {
        throw WorkspaceContextException::bulkInsert(class_basename($this->model));
    }

    // It would empty the table for every workspace at once.
    public function truncate(): void
    {
        throw WorkspaceContextException::missing(class_basename($this->model));
    }

    /**
     * The only insert let through is the one a model makes of itself: exactly its own
     * attributes, one row, for the current workspace. There is no switch to turn this off.
     *
     * @param  array<array-key, mixed>  $values
     */
    private function refuseUnlessOwnRow(array $values): void
    {
        $current = app(WorkspaceContext::class)->id();

        if ($current === null || $values === [] || $values != $this->model->getAttributes() || ($values['workspace_id'] ?? null) !== $current) {
            throw WorkspaceContextException::bulkInsert(class_basename($this->model));
        }
    }

    /**
     * @param  array<array-key, mixed>  $columns
     */
    private function refuseWorkspaceColumn(array $columns): void
    {
        foreach ($columns as $column) {
            if (is_string($column) && preg_match('/(^|\.)"?workspace_id"?$/', $column) === 1) {
                throw WorkspaceContextException::immutable(class_basename($this->model));
            }
        }
    }

    // With no workspace set the write matches no row.
    private function confineToCurrentWorkspace(): void
    {
        // The caller's conditions become one group, so an "or" among them cannot reach past the workspace.
        if ($this->query->wheres !== []) {
            $group = $this->query->forNestedWhere();
            $group->wheres = $this->query->wheres;
            $group->bindings['where'] = $this->query->bindings['where'];
            $this->query->wheres = [];
            $this->query->bindings['where'] = [];
            $this->query->addNestedWhereQuery($group);
        }

        $current = app(WorkspaceContext::class)->id();

        if ($current === null) {
            $this->query->whereRaw('1 = 0');

            return;
        }

        $this->query->where($this->model->qualifyColumn('workspace_id'), $current);
    }
}
