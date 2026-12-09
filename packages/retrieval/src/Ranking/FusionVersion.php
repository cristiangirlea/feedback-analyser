<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Retriever;

/**
 * One immutable definition of reciprocal rank fusion: which keyword and vector versions it
 * merges, the constant k, how many rows each list contributes and the largest final limit.
 *
 * A key's fused score is the sum of 1 / (k + rank) over the lists it appears in, with ranks
 * counted from 1 after each list was cut by its own floor. Ties break by key.
 */
final readonly class FusionVersion
{
    public const int MAX_CANDIDATES = 1000;

    public const int MAX_K = 10000;

    /**
     * @param  string  $name  lower-case letters, digits, dots, dashes and underscores
     * @param  string  $keywordVersion  the name of a registered keyword ranking version
     * @param  string  $vectorVersion  the name of a registered vector ranking version
     * @param  int  $k  the constant added to each rank
     * @param  int  $candidates  rows each list contributes before fusion
     * @param  int  $maxLimit  the largest limit a fused search may ask for
     */
    public function __construct(
        public string $name,
        public string $keywordVersion,
        public string $vectorVersion,
        public int $k = 60,
        public int $candidates = 100,
        public int $maxLimit = Retriever::MAX_LIMIT,
    ) {
        foreach ([$name, $keywordVersion, $vectorVersion] as $named) {
            if (preg_match(RankingVersion::NAME_PATTERN, $named) !== 1) {
                throw new InvalidRanking('A fusion version and the versions it fuses are named with 1 to 64 lower-case letters, digits, dots, dashes or underscores.');
            }
        }
        if ($k < 1 || $k > self::MAX_K) {
            throw new InvalidRanking("Fusion {$name}: k must be between 1 and ".self::MAX_K.'.');
        }
        if ($candidates < 1 || $candidates > self::MAX_CANDIDATES) {
            throw new InvalidRanking("Fusion {$name}: each list contributes between 1 and ".self::MAX_CANDIDATES.' rows.');
        }
        if ($maxLimit < 1 || $maxLimit > Retriever::MAX_LIMIT) {
            throw new InvalidRanking("Fusion {$name}: the limit maximum must be between 1 and ".Retriever::MAX_LIMIT.'.');
        }
    }
}
