<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\ScopeRequired;
use Citable\Retrieval\Exceptions\UndeclaredColumn;
use Citable\Retrieval\Filter;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;

/**
 * A scope checked against a corpus: a WHERE fragment over the alias "d" with its bound values,
 * and the same scope as plain data for the record.
 *
 * @internal
 */
final readonly class ScopeClause
{
    /**
     * @param  list<int|string>  $bindings
     * @param  array{constraints: array<string, int|string|bool>, filters: list<array{column: string, operator: string, value: mixed}>}  $data
     */
    private function __construct(
        public string $sql,
        public array $bindings,
        public string $firstColumn,
        public string $firstValue,
        public array $data,
    ) {}

    public static function of(CorpusShape $corpus, ?Scope $scope): self
    {
        if ($scope === null || $scope->constraints === []) {
            throw new ScopeRequired("A search of {$corpus->name} needs a scope with an equality constraint on every required scope column.");
        }
        if (count($scope->filters) > Scope::MAX_FILTERS) {
            throw new InvalidScope('A scope has at most '.Scope::MAX_FILTERS.' filters.');
        }

        $given = [];
        foreach ($scope->constraints as $column => $value) {
            if (! isset($corpus->requiredScope[$column]) && ! isset($corpus->optionalScope[$column])) {
                throw new UndeclaredColumn("Corpus {$corpus->name} declares no scope column of that name.");
            }
            if (! is_int($value) && ! is_string($value) && ! is_bool($value)) {
                throw new InvalidScope('A scope constraint compares with an integer, a string or a boolean.');
            }
            $given[$column] = $value;
        }

        // Required columns first and in the corpus's order, whatever order the caller wrote.
        $constraints = [];
        foreach ($corpus->requiredScope as $column => $quoted) {
            if (! array_key_exists($column, $given)) {
                throw new ScopeRequired("A search of {$corpus->name} needs an equality constraint on every required scope column.");
            }
            $constraints[$column] = $given[$column];
        }
        $constraints += $given;

        $parts = [];
        $bindings = [];
        foreach ($constraints as $column => $value) {
            $quoted = $corpus->requiredScope[$column] ?? $corpus->optionalScope[$column];
            $parts[] = "d.{$quoted} = ?";
            $bindings[] = self::bindable($value, false);
        }

        $filters = [];
        foreach ($scope->filters as $filter) {
            if (! $filter instanceof Filter) {
                throw new InvalidScope('A scope filter is a Filter.');
            }
            $quoted = $corpus->filterColumns[$filter->column]
                ?? throw new UndeclaredColumn("Corpus {$corpus->name} declares no filter column of that name.");
            [$values, $recorded] = self::filterValues($filter, isset($corpus->floatFilterColumns[$filter->column]));
            if ($filter->operator === Operator::In) {
                $parts[] = "d.{$quoted} IN (".implode(', ', array_fill(0, count($values), '?')).')';
            } else {
                $parts[] = "d.{$quoted} {$filter->operator->value} ?";
            }
            array_push($bindings, ...$values);
            if (count($bindings) > Scope::MAX_VALUES) {
                throw new InvalidScope('A scope binds at most '.Scope::MAX_VALUES.' values in all.');
            }
            $filters[] = [
                'column' => $filter->column,
                'operator' => $filter->operator->value,
                'value' => $recorded,
            ];
        }
        if (count($bindings) > Scope::MAX_VALUES) {
            throw new InvalidScope('A scope binds at most '.Scope::MAX_VALUES.' values in all.');
        }

        $first = array_key_first($corpus->requiredScope);

        return new self(
            implode(' AND ', $parts),
            $bindings,
            $first,
            (string) self::bindable($constraints[$first], false),
            ['constraints' => $constraints, 'filters' => $filters],
        );
    }

    /**
     * The values to bind, and the same values copied for the record at the moment they were
     * checked, so a list the caller still holds a reference into cannot change what is recorded.
     *
     * @return array{non-empty-list<int|string>, mixed}
     */
    private static function filterValues(Filter $filter, bool $floatAllowed): array
    {
        $value = $filter->value;
        if ($filter->operator !== Operator::In) {
            if (is_array($value)) {
                throw new InvalidScope('Only an "in" filter takes a list of values.');
            }

            return [[self::bindable($value, $floatAllowed)], $value];
        }
        if (! is_array($value) || $value === [] || ! array_is_list($value) || count($value) > Scope::MAX_IN_VALUES) {
            throw new InvalidScope('An "in" filter takes a list of 1 to '.Scope::MAX_IN_VALUES.' values.');
        }
        $values = [];
        $recorded = [];
        foreach ($value as $item) {
            $values[] = self::bindable($item, $floatAllowed);
            $recorded[] = $item;
        }

        return [$values, $recorded];
    }

    // Each accepted type has one stated text form for PostgreSQL; nothing else is cast.
    private static function bindable(mixed $value, bool $floatAllowed): int|string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (! Text::storable($value)) {
                throw new InvalidScope('A scope string is UTF-8 text without NUL characters.');
            }
            if (mb_strlen($value, 'UTF-8') > Scope::MAX_VALUE_LENGTH) {
                throw new InvalidScope('A scope string has at most '.Scope::MAX_VALUE_LENGTH.' characters.');
            }

            return $value;
        }
        if (is_float($value) && $floatAllowed && is_finite($value)) {
            return Text::double($value);
        }

        throw new InvalidScope('A scope value is a string, an integer or a boolean, or a finite float where the corpus allows one.');
    }
}
