<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use Citable\Retrieval\Exceptions\InvalidScope;

/**
 * What a search may see: an equality constraint on every scope column the corpus requires, more
 * on its optional scope columns, and optional filters. It is checked against the corpus when the
 * search runs.
 *
 * Values are taken as they come and checked by their exact type when the search runs, so PHP
 * never turns a caller's 1.0 into 1: a constraint is a string, an integer or a boolean.
 */
final readonly class Scope
{
    /** A scope string longer than this many characters is refused. */
    public const int MAX_VALUE_LENGTH = 255;

    public const int MAX_FILTERS = 16;

    public const int MAX_IN_VALUES = 100;

    /** Constraints and filter values together. */
    public const int MAX_VALUES = 200;

    /**
     * @param  array<string, mixed>  $constraints  column name to the value it must equal
     * @param  array<array-key, mixed>  $filters  a list of Filter
     */
    public function __construct(
        public array $constraints = [],
        public array $filters = [],
    ) {}

    public static function where(string $column, mixed $value): self
    {
        return new self([$column => $value]);
    }

    /** Adds a constraint; a column that already has one is refused, so a scope can only narrow. */
    public function andWhere(string $column, mixed $value): self
    {
        if (array_key_exists($column, $this->constraints)) {
            throw new InvalidScope('A scope column carries one equality constraint; a second one would replace it.');
        }

        return new self([...$this->constraints, $column => $value], $this->filters);
    }

    /**
     * @param  mixed  $value  a string, an integer or a boolean, a float on a column the corpus declares for floats, or a list of those with Operator::In
     */
    public function filter(string $column, Operator $operator, mixed $value): self
    {
        return new self($this->constraints, [...$this->filters, new Filter($column, $operator, $value)]);
    }
}
