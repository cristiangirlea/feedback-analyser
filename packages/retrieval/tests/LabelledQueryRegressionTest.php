<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Ranking\ShippedRankings;

/** Pins what the shipped ranking finds, so a ranking change shows up as a change to this file. */
final class LabelledQueryRegressionTest extends TestCase
{
    private const int CUT_OFF = 3;

    // Queries the shipped version is known not to answer within the cut-off.
    private const array MISSES = ['rude staff', 'broken on arrival'];

    private const float HIT_RATE = 0.9167;

    // The mean of 1 / rank of the first relevant hit, with 0 for a miss.
    private const float MEAN_RECIPROCAL_RANK = 0.9167;

    // Queries whose first relevant hit is not the first result, with its rank.
    private const array FIRST_RELEVANT_BELOW_TOP = [];

    public function test_the_shipped_version_keeps_its_hit_rate_and_ranks(): void
    {
        /** @var array{texts: array<int, string>, queries: array<string, list<int>>} $fixture */
        $fixture = require __DIR__.'/Fixtures/labelled.php';
        foreach ($fixture['texts'] as $id => $text) {
            $this->note($id, 1, $text);
        }

        $misses = [];
        $belowTop = [];
        $reciprocalRanks = 0.0;
        foreach ($fixture['queries'] as $query => $relevant) {
            $result = $this->search($query, limit: self::CUT_OFF, ranking: ShippedRankings::KEYWORD_ENGLISH_V1);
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
        self::assertGreaterThanOrEqual(24, $total);
        self::assertGreaterThanOrEqual(36, count($fixture['texts']));
        self::assertSame(self::MISSES, $misses);
        self::assertSame(self::HIT_RATE, round(($total - count($misses)) / $total, 4));
        self::assertSame(self::FIRST_RELEVANT_BELOW_TOP, $belowTop);
        self::assertSame(self::MEAN_RECIPROCAL_RANK, round($reciprocalRanks / $total, 4));
    }
}
