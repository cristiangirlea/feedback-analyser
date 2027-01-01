<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** The hits of one search, in order, with the id of its record and the reason for the outcome. */
final readonly class SearchResult
{
    /**
     * @param  list<Hit>  $hits  ordered by score, highest first, then by key; with rerank, by the reranker's score, then by fused rank
     * @param  string|null  $reranker  the reranker's name and version when it ran; null in the other modes and when there was nothing to rerank
     * @param  float|null  $decidingScore  the score a threshold is compared with; in the fused mode the best similarity of the whole vector list
     */
    public function __construct(
        public string $recordId,
        public array $hits,
        public Outcome $outcome,
        public Mode $mode,
        public string $rankingVersion,
        public int $limit,
        public ?string $reranker = null,
        public ?float $decidingScore = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->hits === [];
    }

    /** True when rows matched and the score floor refused every one of them. */
    public function floorRefused(): bool
    {
        return $this->outcome === Outcome::BelowFloor;
    }

    /**
     * @return list<int|string>
     */
    public function keys(): array
    {
        return array_map(static fn (Hit $hit): int|string => $hit->key, $this->hits);
    }
}
