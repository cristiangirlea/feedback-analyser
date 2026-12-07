<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** The hits of one search, in order, with the id of its record and the reason for the outcome. */
final readonly class SearchResult
{
    /**
     * @param  list<Hit>  $hits  ordered by score, highest first, then by key
     */
    public function __construct(
        public string $recordId,
        public array $hits,
        public Outcome $outcome,
        public Mode $mode,
        public string $rankingVersion,
        public int $limit,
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
