<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

final class Rows
{
    /**
     * The rows of a query and the number of rows of a second one, read by one statement, so both
     * are of one moment also when the first has no row: the count is the statement's one row,
     * and the rows are joined to it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Builder<TModel>  $counted
     * @param  string|null  $orderBy  the column the rows keep their order by
     * @return array{Collection<int, TModel>, int}
     */
    public static function withTotal(Builder $rows, Builder $counted, ?string $orderBy = null): array
    {
        $model = $rows->getModel();
        // Both stay model queries, so each carries the workspace scope into the statement.
        $total = (clone $counted)->reorder()->selectRaw('count(*) as list_total');
        $statement = $model->getConnection()->query()
            ->fromSub($total, 'counted')
            ->leftJoinSub($rows, 'page_rows', fn (JoinClause $join) => $join->on(new Expression('true'), '=', new Expression('true')))
            ->select(['counted.list_total', 'page_rows.*'])
            ->when($orderBy !== null, fn (QueryBuilder $query) => $query->orderBy('page_rows.'.$orderBy));

        $found = $statement->get();
        $first = $found->first();
        $count = is_object($first) && is_numeric($first->list_total ?? null) ? (int) $first->list_total : 0;
        $attributes = [];
        foreach ($found as $row) {
            $values = (array) $row;
            unset($values['list_total']);
            // The one row of an empty page carries the count alone.
            if (($values[$model->getKeyName()] ?? null) !== null) {
                $attributes[] = $values;
            }
        }

        // The relations the rows query asked for are loaded as its own get() would.
        $models = $rows->eagerLoadRelations($model->newQuery()->hydrate($attributes)->all());

        return [$model->newCollection($models), $count];
    }
}
