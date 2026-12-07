<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** One optional filter of a scope, on a column the corpus declared for filtering. */
final readonly class Filter
{
    /**
     * @param  mixed  $value  checked by exact type when the search runs; a list only with Operator::In, and a date goes in as a string
     */
    public function __construct(
        public string $column,
        public Operator $operator,
        public mixed $value,
    ) {}
}
