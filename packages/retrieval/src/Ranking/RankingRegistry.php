<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\Exceptions\UnknownRanking;

/** The ranking versions a search may name. A name is defined once and never redefined. */
final class RankingRegistry
{
    /** @var array<string, RankingVersion> */
    private array $versions = [];

    public static function withShippedVersions(): self
    {
        $registry = new self;
        $registry->register(ShippedRankings::keywordEnglishV1());

        return $registry;
    }

    public function register(RankingVersion $version): void
    {
        if (isset($this->versions[$version->name])) {
            throw new RankingAlreadyDefined("Ranking {$version->name} is already defined; a changed ranking needs a new name.");
        }
        $this->versions[$version->name] = $version;
    }

    public function get(string $name): RankingVersion
    {
        // A name of another shape is never echoed: it comes from a request and may hold anything.
        if (preg_match(RankingVersion::NAME_PATTERN, $name) !== 1) {
            throw new UnknownRanking('The ranking name asked for is not a ranking version name.');
        }

        return $this->versions[$name] ?? throw new UnknownRanking("No ranking version is registered as {$name}.");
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
}
