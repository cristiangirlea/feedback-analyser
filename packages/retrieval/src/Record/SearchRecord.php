<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Citable\Retrieval\Hit;
use Citable\Retrieval\ListRank;
use Citable\Retrieval\Mode;
use DateTimeImmutable;

/** What is kept of one search. It is written once and never changed. */
final readonly class SearchRecord
{
    /**
     * @param  string  $id  a random UUID, so an id says nothing about other searches
     * @param  string  $scopeColumn  the corpus's first required scope column, kept apart for row policies
     * @param  array<string, mixed>  $scope  the whole scope: constraints and filters with their values
     * @param  string  $rankingVersion  the keyword, vector or fusion version's name; its definition names the model and the parts
     * @param  string|null  $queryDigest  keyed HMAC-SHA-256 of the query text in hexadecimal, or null when switched off or the search had no words
     * @param  string|null  $queryText  null when the host does not store query text or the search had no words
     * @param  list<Hit>  $hits  the returned rows in order
     * @param  bool  $floorRefused  true when rows matched and the floor refused them all
     * @param  string|null  $reranker  the reranker's name and version when it ran, null otherwise
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $searchedAt,
        public string $corpus,
        public Mode $mode,
        public string $rankingVersion,
        public string $scopeColumn,
        public string $scopeValue,
        public array $scope,
        public ?string $queryDigest,
        public ?string $queryText,
        public int $limit,
        public array $hits,
        public bool $floorRefused,
        public int $durationMicroseconds,
        public ?string $reranker = null,
    ) {}

    /**
     * Each key and its score; a hit of a fused mode adds its rank and score in each list it came from, and with rerank its fused rank and score.
     *
     * @return list<array{key: int|string, score: float, lists?: array<string, array{rank: int, score: float}>}>
     */
    public function results(): array
    {
        return array_map(static function (Hit $hit): array {
            $result = ['key' => $hit->key, 'score' => $hit->score];
            if ($hit->lists !== []) {
                $result['lists'] = array_map(static fn (ListRank $list): array => ['rank' => $list->rank, 'score' => $list->score], $hit->lists);
            }

            return $result;
        }, $this->hits);
    }
}
