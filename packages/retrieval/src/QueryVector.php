<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/**
 * The query as a vector, made by the caller: the package embeds nothing. It is checked against
 * the vector ranking version when the search runs, and never stored.
 */
final readonly class QueryVector
{
    /**
     * @param  array<array-key, mixed>  $values  a list of finite floats or integers, checked by exact type when the search runs
     * @param  string  $model  the identity of the model that made the vector, a name and a version or hash as one string
     */
    public function __construct(
        public array $values,
        public string $model,
    ) {}
}
