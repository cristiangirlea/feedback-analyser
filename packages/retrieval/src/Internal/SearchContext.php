<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Illuminate\Database\ConnectionInterface;

/** @internal */
final readonly class SearchContext
{
    public function __construct(
        public ConnectionInterface $connection,
        public bool $nested,
        public CorpusShape $corpus,
        #[\SensitiveParameter]
        public ScopeClause $scope,
        public int $spentNanoseconds,
    ) {}
}
