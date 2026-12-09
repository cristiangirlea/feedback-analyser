<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Ranking\VectorRankingVersion;

/** Pins what the fused mode finds on the labelled texts, so a fusion change shows up as a change to this file. */
final class FusedRegressionTest extends VectorTestCase
{
    private const int CUT_OFF = 3;

    // Queries the fused mode is known not to answer within the cut-off.
    private const array MISSES = [];

    private const float HIT_RATE = 1.0;

    // The mean of 1 / rank of the first relevant hit, with 0 for a miss.
    private const float MEAN_RECIPROCAL_RANK = 0.9792;

    // Queries whose first relevant hit is not the first result, with its rank.
    // The courier text is found by the vector list alone, and a text both lists find comes first.
    private const array FIRST_RELEVANT_BELOW_TOP = ['broken on arrival' => 2];

    protected function dimensions(): int
    {
        return 8;
    }

    public function test_the_fused_mode_keeps_its_hit_rate_and_ranks(): void
    {
        /** @var array{texts: array<int, string>, queries: array<string, list<int>>} $fixture */
        $fixture = require __DIR__.'/Fixtures/labelled.php';
        /** @var array{texts: array<int, list<float>>, queries: array<string, list<float>>} $vectors */
        $vectors = require __DIR__.'/Fixtures/labelled_vectors.php';
        self::assertSame(array_keys($fixture['texts']), array_keys($vectors['texts']));
        self::assertSame(array_keys($fixture['queries']), array_keys($vectors['queries']));
        foreach ($fixture['texts'] as $id => $text) {
            $this->vnote($id, 1, $vectors['texts'][$id], $text);
        }
        // The shipped keyword version with its floor, fused with a vector version that has one too.
        $this->registry()->register(new VectorRankingVersion('vector-labelled', self::MODEL, 8, 0.5));
        $this->registry()->register(new FusionVersion('fused-shipped', ShippedRankings::KEYWORD_ENGLISH_V1, 'vector-labelled'));

        $misses = [];
        $belowTop = [];
        $reciprocalRanks = 0.0;
        foreach ($fixture['queries'] as $query => $relevant) {
            $result = $this->fusedSearch($query, $vectors['queries'][$query], limit: self::CUT_OFF, ranking: 'fused-shipped');
            $rank = null;
            foreach ($result->keys() as $position => $key) {
                if (in_array($key, $relevant, true)) {
                    $rank = $position + 1;
                    break;
                }
            }
            if ($rank === null) {
                $misses[] = $query;

                continue;
            }
            $reciprocalRanks += 1 / $rank;
            if ($rank > 1) {
                $belowTop[$query] = $rank;
            }
        }

        $total = count($fixture['queries']);
        self::assertSame(24, $total);
        self::assertSame(
            [self::MISSES, self::HIT_RATE, self::FIRST_RELEVANT_BELOW_TOP, self::MEAN_RECIPROCAL_RANK],
            [$misses, round(($total - count($misses)) / $total, 4), $belowTop, round($reciprocalRanks / $total, 4)],
        );
    }
}
