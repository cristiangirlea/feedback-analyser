<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\Exceptions\UnknownRanking;

/**
 * The ranking versions a search may name: keyword, vector and fusion versions share one set of
 * names, so a stored name means one definition. A name is defined once and never redefined.
 */
final class RankingRegistry
{
    /** @var array<string, RankingVersion|VectorRankingVersion|FusionVersion> */
    private array $versions = [];

    public static function withShippedVersions(): self
    {
        $registry = new self;
        $registry->register(ShippedRankings::keywordEnglishV1());

        return $registry;
    }

    /**
     * A fusion version is accepted only once the keyword and vector versions it names are.
     */
    public function register(RankingVersion|VectorRankingVersion|FusionVersion $version): void
    {
        if (isset($this->versions[$version->name])) {
            throw new RankingAlreadyDefined("Ranking {$version->name} is already defined; a changed ranking needs a new name.");
        }
        if ($version instanceof FusionVersion) {
            if (! ($this->versions[$version->keywordVersion] ?? null) instanceof RankingVersion) {
                throw new InvalidRanking("Fusion {$version->name}: {$version->keywordVersion} is not a registered keyword ranking version.");
            }
            if (! ($this->versions[$version->vectorVersion] ?? null) instanceof VectorRankingVersion) {
                throw new InvalidRanking("Fusion {$version->name}: {$version->vectorVersion} is not a registered vector ranking version.");
            }
        }
        $this->versions[$version->name] = $version;
    }

    /** A keyword ranking version. */
    public function get(string $name): RankingVersion
    {
        $version = $this->find($name);

        return $version instanceof RankingVersion ? $version : throw new UnknownRanking("Ranking {$name} is not a keyword ranking version.");
    }

    public function vector(string $name): VectorRankingVersion
    {
        $version = $this->find($name);

        return $version instanceof VectorRankingVersion ? $version : throw new UnknownRanking("Ranking {$name} is not a vector ranking version.");
    }

    public function fusion(string $name): FusionVersion
    {
        $version = $this->find($name);

        return $version instanceof FusionVersion ? $version : throw new UnknownRanking("Ranking {$name} is not a fusion version.");
    }

    public function has(string $name): bool
    {
        return isset($this->versions[$name]);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        // PHP turns a key such as '123' into an integer; a name is always a string.
        return array_map(strval(...), array_keys($this->versions));
    }

    private function find(string $name): RankingVersion|VectorRankingVersion|FusionVersion
    {
        // A name of another shape is never echoed: it comes from a request and may hold anything.
        if (preg_match(RankingVersion::NAME_PATTERN, $name) !== 1) {
            throw new UnknownRanking('The ranking name asked for is not a ranking version name.');
        }

        return $this->versions[$name] ?? throw new UnknownRanking("No ranking version is registered as {$name}.");
    }
}
