<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\InvalidRanking;

/** The four field weights of a ranking version, copied by value and fixed for good. */
final readonly class Weights
{
    public const array LABELS = ['A', 'B', 'C', 'D'];

    public function __construct(
        public float $a = 1.0,
        public float $b = 0.4,
        public float $c = 0.2,
        public float $d = 0.1,
    ) {
        foreach ([$a, $b, $c, $d] as $weight) {
            // PostgreSQL's ts_rank refuses a weight outside this range when a row matches.
            if (! is_finite($weight) || $weight < 0.0 || $weight > 1.0) {
                throw new InvalidRanking('Every field weight lies between 0 and 1.');
            }
        }
    }
}
