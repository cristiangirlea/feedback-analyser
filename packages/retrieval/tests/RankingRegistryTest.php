<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\Exceptions\UnknownRanking;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Ranking\Weights;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

final class RankingRegistryTest extends TestCase
{
    public function test_the_shipped_version_is_registered(): void
    {
        $registry = RankingRegistry::withShippedVersions();

        self::assertSame(['keyword-en-v1'], $registry->names());
        self::assertTrue($registry->has('keyword-en-v1'));
        self::assertEquals(ShippedRankings::keywordEnglishV1(), $registry->get('keyword-en-v1'));
    }

    public function test_a_name_cannot_be_redefined(): void
    {
        $registry = RankingRegistry::withShippedVersions();

        try {
            $registry->register(new RankingVersion('keyword-en-v1', scoreFloor: 0.0));
            self::fail('The redefinition went through.');
        } catch (RankingAlreadyDefined) {
            self::assertEquals(ShippedRankings::keywordEnglishV1(), $registry->get('keyword-en-v1'));
        }
    }

    public function test_the_same_definition_cannot_be_registered_twice_either(): void
    {
        $registry = RankingRegistry::withShippedVersions();

        $this->expectException(RankingAlreadyDefined::class);
        $registry->register(ShippedRankings::keywordEnglishV1());
    }

    public function test_a_new_name_is_accepted_and_used(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->variant('keyword-en-v2', scoreFloor: 0.0);

        $result = $this->search('parcel', ranking: 'keyword-en-v2');

        self::assertSame('keyword-en-v2', $result->rankingVersion);
        self::assertSame('keyword-en-v2', $this->record($result->recordId)['ranking_version']);
    }

    public function test_an_unknown_name_is_refused_before_any_query_runs(): void
    {
        $before = $this->statementsRun();

        try {
            $this->search('parcel', ranking: 'nobody-defined-this');
            self::fail('The search was not refused.');
        } catch (UnknownRanking) {
            self::assertSame($before, $this->statementsRun());
        }
    }

    public function test_a_requested_name_of_another_shape_is_refused_without_being_echoed(): void
    {
        $names = ["keyword\nERROR forged line", 'Keyword-EN', '', str_repeat('a', 65), 'keyword en', "keyword\0"];

        foreach ($names as $name) {
            $before = $this->statementsRun();
            try {
                $this->search('parcel', ranking: $name);
                self::fail('The search was not refused.');
            } catch (UnknownRanking $e) {
                self::assertSame('The ranking name asked for is not a ranking version name.', $e->getMessage());
                self::assertSame($before, $this->statementsRun());
            }
        }
    }

    public function test_a_version_is_immutable(): void
    {
        self::assertTrue((new \ReflectionClass(RankingVersion::class))->isReadOnly());
        self::assertTrue((new \ReflectionClass(Weights::class))->isReadOnly());
    }

    public function test_the_weights_of_a_version_cannot_change_through_a_reference(): void
    {
        $source = ['a' => 1.0, 'b' => 0.4, 'c' => 0.2, 'd' => 0.1];
        $held = &$source['a'];
        $version = new RankingVersion('held', 0.0, weights: new Weights(...$source));

        $held = 0.2;

        self::assertSame(0.2, $source['a']);
        self::assertSame(1.0, $version->weights->a);
        self::assertSame(['a' => 1.0, 'b' => 0.4, 'c' => 0.2, 'd' => 0.1], get_object_vars($version->weights));
    }

    public function test_the_weights_at_both_ends_of_the_range_search_without_error(): void
    {
        $this->note(1, 1, 'the parcel arrived late', title: 'parcel');
        $this->define(new RankingVersion('ends', 0.0, weights: new Weights(a: 1.0, b: 0.0, c: 0.0, d: 1.0)));

        self::assertSame([1], $this->search('parcel', ranking: 'ends')->keys());
    }

    public function test_a_name_made_of_digits_is_listed_as_a_string(): void
    {
        $registry = new RankingRegistry;
        $registry->register(new RankingVersion('123', 0.0));

        self::assertSame(['123'], $registry->names());
        self::assertTrue($registry->has('123'));
    }

    /**
     * @return array<string, array{Closure(): RankingVersion}>
     */
    public static function badDefinitions(): array
    {
        return [
            'empty name' => [static fn () => new RankingVersion('', 0.1)],
            'upper-case name' => [static fn () => new RankingVersion('Keyword', 0.1)],
            'negative floor' => [static fn () => new RankingVersion('x', -0.1)],
            'infinite floor' => [static fn () => new RankingVersion('x', INF)],
            'configuration with a quote' => [static fn () => new RankingVersion('x', 0.1, textSearchConfig: "english'")],
            'negative weight' => [static fn () => new RankingVersion('x', 0.1, weights: new Weights(d: -0.1))],
            'weight over one' => [static fn () => new RankingVersion('x', 0.1, weights: new Weights(a: 2.0))],
            'weight just over one' => [static fn () => new RankingVersion('x', 0.1, weights: new Weights(b: 1.0000001))],
            'weight that is not a number' => [static fn () => new RankingVersion('x', 0.1, weights: new Weights(c: NAN))],
            'normalisation out of range' => [static fn () => new RankingVersion('x', 0.1, normalisation: 64)],
            'no terms' => [static fn () => new RankingVersion('x', 0.1, maxTerms: 0)],
            'zero share' => [static fn () => new RankingVersion('x', 0.1, commonTermShare: 0.0)],
            'share over one' => [static fn () => new RankingVersion('x', 0.1, commonTermShare: 1.5)],
            'zero row minimum' => [static fn () => new RankingVersion('x', 0.1, commonTermMinRows: 0)],
        ];
    }

    /**
     * @param  Closure(): RankingVersion  $define
     */
    #[DataProvider('badDefinitions')]
    public function test_a_definition_outside_its_ranges_is_refused(Closure $define): void
    {
        $this->expectException(InvalidRanking::class);

        $define();
    }
}
