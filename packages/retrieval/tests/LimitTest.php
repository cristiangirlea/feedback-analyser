<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Settings;
use PHPUnit\Framework\Attributes\DataProvider;

final class LimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Limits are tested apart from the floor: a third of the rows match, too many to clear it.
        $this->variant('no-floor', scoreFloor: 0.0);
        $this->retrieverWith(new Settings(ranking: 'no-floor'));
        for ($id = 1; $id <= 120; $id++) {
            $this->note($id, 1, $id % 3 === 0 ? 'the parcel arrived late' : 'the weather was fine');
        }
    }

    public function test_the_default_limit_applies_when_none_is_given(): void
    {
        $result = $this->search('parcel');

        self::assertCount(10, $result->hits);
        self::assertSame(10, $result->limit);
        self::assertSame([3, 6, 9, 12, 15, 18, 21, 24, 27, 30], $result->keys());
    }

    public function test_the_default_limit_is_a_setting(): void
    {
        $this->retrieverWith(new Settings(ranking: 'no-floor', defaultLimit: 4));

        self::assertCount(4, $this->search('parcel')->hits);
    }

    public function test_a_limit_inside_the_bounds_is_honoured(): void
    {
        self::assertCount(1, $this->search('parcel', limit: 1)->hits);
        self::assertCount(25, $this->search('parcel', limit: 25)->hits);
    }

    public function test_the_hard_maximum_is_accepted_and_returns_no_more(): void
    {
        self::assertSame(100, Retriever::MAX_LIMIT);

        for ($id = 121; $id <= 400; $id++) {
            $this->note($id, 1, $id % 3 === 0 ? 'the parcel arrived late' : 'the weather was fine');
        }

        self::assertCount(100, $this->search('parcel', limit: 100)->hits);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function limitsOutOfBounds(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'one over' => [101], 'huge' => [PHP_INT_MAX]];
    }

    #[DataProvider('limitsOutOfBounds')]
    public function test_a_limit_outside_the_bounds_is_refused_before_any_query_runs(int $limit): void
    {
        $before = $this->statementsRun();

        try {
            $this->search('parcel', limit: $limit);
            self::fail('The search was not refused.');
        } catch (LimitOutOfBounds) {
            self::assertSame($before, $this->statementsRun());
        }
    }

    public function test_a_default_limit_over_the_hard_maximum_is_refused_as_a_setting(): void
    {
        $this->expectException(InvalidConfiguration::class);

        new Settings(defaultLimit: 101);
    }
}
