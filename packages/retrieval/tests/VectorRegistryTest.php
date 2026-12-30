<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\Exceptions\UnknownRanking;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Ranking\Distance;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

final class VectorRegistryTest extends TestCase
{
    private const string MODEL = 'test-model@1';

    private static function registry(): RankingRegistry
    {
        $registry = RankingRegistry::withShippedVersions();
        $registry->register(new VectorRankingVersion('vec', self::MODEL, 3, 0.5));
        $registry->register(new FusionVersion('fused', 'keyword-en-v1', 'vec'));

        return $registry;
    }

    public function test_the_package_ships_no_vector_or_fusion_version(): void
    {
        self::assertSame(['keyword-en-v1'], RankingRegistry::withShippedVersions()->names());
    }

    public function test_a_mode_enum_has_the_four_modes(): void
    {
        self::assertSame(['keyword', 'vector', 'fused', 'fused_rerank'], array_map(static fn (Mode $mode): string => $mode->value, Mode::cases()));
    }

    public function test_a_vector_version_cannot_be_redefined(): void
    {
        $registry = self::registry();

        try {
            $registry->register(new VectorRankingVersion('vec', 'another-model@2', 3, 0.0));
            self::fail('The redefinition went through.');
        } catch (RankingAlreadyDefined) {
            self::assertEquals(new VectorRankingVersion('vec', self::MODEL, 3, 0.5), $registry->vector('vec'));
        }
    }

    public function test_a_fusion_version_cannot_be_redefined(): void
    {
        $registry = self::registry();

        try {
            $registry->register(new FusionVersion('fused', 'keyword-en-v1', 'vec', k: 10));
            self::fail('The redefinition went through.');
        } catch (RankingAlreadyDefined) {
            self::assertSame(60, $registry->fusion('fused')->k);
        }
    }

    public function test_the_three_kinds_share_one_set_of_names(): void
    {
        $registry = self::registry();

        foreach ([
            static fn () => $registry->register(new VectorRankingVersion('keyword-en-v1', self::MODEL, 3, 0.5)),
            static fn () => $registry->register(new FusionVersion('vec', 'keyword-en-v1', 'vec')),
            static fn () => $registry->register(new RankingVersion('fused', 0.0)),
        ] as $register) {
            try {
                $register();
                self::fail('A name of another kind was taken over.');
            } catch (RankingAlreadyDefined) {
                // The name stays with its first definition.
            }
        }
        self::assertSame(['keyword-en-v1', 'vec', 'fused'], $registry->names());
    }

    public function test_each_lookup_returns_its_own_kind_only(): void
    {
        $registry = self::registry();

        self::assertInstanceOf(RankingVersion::class, $registry->get('keyword-en-v1'));
        self::assertInstanceOf(VectorRankingVersion::class, $registry->vector('vec'));
        self::assertInstanceOf(FusionVersion::class, $registry->fusion('fused'));

        foreach ([
            static fn () => $registry->get('vec'),
            static fn () => $registry->get('fused'),
            static fn () => $registry->vector('keyword-en-v1'),
            static fn () => $registry->vector('fused'),
            static fn () => $registry->fusion('vec'),
            static fn () => $registry->fusion('keyword-en-v1'),
            static fn () => $registry->vector("vec\nforged"),
        ] as $lookup) {
            try {
                $lookup();
                self::fail('A lookup returned a version of another kind.');
            } catch (UnknownRanking) {
                // Refused, as it should be.
            }
        }
    }

    public function test_a_fusion_version_needs_its_parts_registered_and_of_the_right_kind(): void
    {
        $registry = self::registry();

        foreach ([
            new FusionVersion('f1', 'missing', 'vec'),
            new FusionVersion('f2', 'keyword-en-v1', 'missing'),
            new FusionVersion('f3', 'vec', 'vec'),
            new FusionVersion('f4', 'keyword-en-v1', 'keyword-en-v1'),
            new FusionVersion('f5', 'fused', 'vec'),
        ] as $fusion) {
            try {
                $registry->register($fusion);
                self::fail('A fusion of parts that are not there was accepted.');
            } catch (InvalidRanking) {
                self::assertFalse($registry->has($fusion->name));
            }
        }
    }

    public function test_the_versions_are_immutable(): void
    {
        self::assertTrue((new ReflectionClass(VectorRankingVersion::class))->isReadOnly());
        self::assertTrue((new ReflectionClass(FusionVersion::class))->isReadOnly());
    }

    public function test_the_defaults_are_cosine_and_the_fusion_settled_on(): void
    {
        $vector = new VectorRankingVersion('vec', self::MODEL, 3, 0.5);
        $fusion = new FusionVersion('fused', 'keyword-en-v1', 'vec');

        self::assertSame(Distance::Cosine, $vector->distance);
        self::assertSame([60, 100, 100], [$fusion->k, $fusion->candidates, $fusion->maxLimit]);
    }

    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function badDefinitions(): array
    {
        return [
            'vector: bad name' => [static fn () => new VectorRankingVersion('Vec', 'm', 3, 0.5)],
            'vector: empty model' => [static fn () => new VectorRankingVersion('v', '', 3, 0.5)],
            'vector: model with a newline' => [static fn () => new VectorRankingVersion('v', "m\nforged", 3, 0.5)],
            'vector: model with a nul' => [static fn () => new VectorRankingVersion('v', "m\0", 3, 0.5)],
            'vector: overlong model' => [static fn () => new VectorRankingVersion('v', str_repeat('m', 256), 3, 0.5)],
            'vector: no dimensions' => [static fn () => new VectorRankingVersion('v', 'm', 0, 0.5)],
            'vector: too many dimensions' => [static fn () => new VectorRankingVersion('v', 'm', 16001, 0.5)],
            'vector: floor over one' => [static fn () => new VectorRankingVersion('v', 'm', 3, 1.0000001)],
            'vector: floor under minus one' => [static fn () => new VectorRankingVersion('v', 'm', 3, -1.0000001)],
            'vector: floor not a number' => [static fn () => new VectorRankingVersion('v', 'm', 3, NAN)],
            'fusion: bad name' => [static fn () => new FusionVersion('F', 'a', 'b')],
            'fusion: bad part name' => [static fn () => new FusionVersion('f', 'a b', 'b')],
            'fusion: zero k' => [static fn () => new FusionVersion('f', 'a', 'b', k: 0)],
            'fusion: no candidates' => [static fn () => new FusionVersion('f', 'a', 'b', candidates: 0)],
            'fusion: too many candidates' => [static fn () => new FusionVersion('f', 'a', 'b', candidates: 1001)],
            'fusion: limit over the maximum' => [static fn () => new FusionVersion('f', 'a', 'b', maxLimit: 101)],
            'fusion: zero limit' => [static fn () => new FusionVersion('f', 'a', 'b', maxLimit: 0)],
        ];
    }

    /**
     * @param  Closure(): mixed  $define
     */
    #[DataProvider('badDefinitions')]
    public function test_a_definition_outside_its_ranges_is_refused(Closure $define): void
    {
        $this->expectException(InvalidRanking::class);

        $define();
    }

    public function test_the_ends_of_the_ranges_are_accepted(): void
    {
        self::assertSame(-1.0, (new VectorRankingVersion('v', str_repeat('m', 255), 16000, -1.0))->similarityFloor);
        self::assertSame(1.0, (new VectorRankingVersion('v', 'm', 1, 1.0))->similarityFloor);
        self::assertSame(1000, (new FusionVersion('f', 'a', 'b', k: 1, candidates: 1000, maxLimit: 1))->candidates);
    }
}
