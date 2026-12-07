<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** One search: the words, the scope, and optionally the limit, the mode and the ranking version. */
final readonly class SearchRequest
{
    /**
     * @param  Scope|null  $scope  required; null is accepted so that its absence is refused with a typed exception
     * @param  int|null  $limit  null uses the configured default
     * @param  string|null  $ranking  null uses the configured ranking version
     */
    public function __construct(
        public string $query,
        public ?Scope $scope = null,
        public ?int $limit = null,
        public Mode $mode = Mode::Keyword,
        public ?string $ranking = null,
    ) {}
}
