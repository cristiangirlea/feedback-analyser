<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** One search: the words, the scope, and optionally the limit, the mode, the ranking version and the query vector. */
final readonly class SearchRequest
{
    /**
     * @param  string  $query  the words; a vector search takes none, so it is empty there
     * @param  Scope|null  $scope  required; null is accepted so that its absence is refused with a typed exception
     * @param  int|null  $limit  null uses the configured default
     * @param  string|null  $ranking  the keyword, vector or fusion version for the mode; null uses the configured keyword version, and the other modes must name theirs
     * @param  QueryVector|null  $vector  required in the vector and fused modes, refused in the keyword mode
     * @param  int|null  $rerankBudgetMilliseconds  the time the rerank step may take; null uses the configured budget, and only the fused mode with rerank takes one
     */
    public function __construct(
        public string $query,
        public ?Scope $scope = null,
        public ?int $limit = null,
        public Mode $mode = Mode::Keyword,
        public ?string $ranking = null,
        public ?QueryVector $vector = null,
        public ?int $rerankBudgetMilliseconds = null,
    ) {}
}
