<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\InvalidIdentifier;
use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Internal\Identifier;
use Citable\Retrieval\Internal\Text;

/**
 * One immutable definition of the keyword ranking. A change to any value is a new version with a
 * new name, so a stored name always means the same ranking.
 *
 * A row's score is the sum, over the kept terms it matches, of the term's rarity in the scope
 * (between 0 and 1) times PostgreSQL's ts_rank for that term.
 */
final readonly class RankingVersion
{
    /** What a ranking version name looks like, in a definition and in a request. */
    public const string NAME_PATTERN = '/\A[a-z0-9][a-z0-9._-]{0,63}\z/';

    /**
     * @param  string  $name  lower-case letters, digits, dots, dashes and underscores
     * @param  float  $scoreFloor  a row scoring at or above it is returned
     * @param  string  $textSearchConfig  a PostgreSQL text search configuration; it drops its stop words
     * @param  int  $normalisation  the ts_rank normalisation bit mask
     * @param  int  $maxTerms  distinct words read from a query; later ones are ignored
     * @param  float  $commonTermShare  a term matching more than this share of the scope's rows is dropped
     * @param  int  $commonTermMinRows  scopes with fewer rows drop no term as common
     */
    public function __construct(
        public string $name,
        public float $scoreFloor,
        public string $textSearchConfig = 'english',
        public Weights $weights = new Weights,
        public int $normalisation = 1,
        public QuerySyntax $querySyntax = QuerySyntax::Words,
        public int $maxTerms = 32,
        public float $commonTermShare = 0.5,
        public int $commonTermMinRows = 25,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidRanking('A ranking version name is 1 to 64 lower-case letters, digits, dots, dashes or underscores.');
        }
        try {
            Identifier::quote($textSearchConfig);
        } catch (InvalidIdentifier) {
            throw new InvalidRanking("Ranking {$name}: the text search configuration is not a plain identifier.");
        }
        if (! is_finite($scoreFloor) || $scoreFloor < 0.0) {
            throw new InvalidRanking("Ranking {$name}: the score floor must be a finite number, zero or above.");
        }
        if ($normalisation < 0 || $normalisation > 63) {
            throw new InvalidRanking("Ranking {$name}: the normalisation is a bit mask between 0 and 63.");
        }
        if ($maxTerms < 1 || $maxTerms > 256) {
            throw new InvalidRanking("Ranking {$name}: the term limit must be between 1 and 256.");
        }
        if (! is_finite($commonTermShare) || $commonTermShare <= 0.0 || $commonTermShare > 1.0) {
            throw new InvalidRanking("Ranking {$name}: the common-term share must be above 0 and at most 1.");
        }
        if ($commonTermMinRows < 1) {
            throw new InvalidRanking("Ranking {$name}: the common-term row minimum must be at least 1.");
        }
    }

    /**
     * The one place the floor is compared: at or above it is returned. PostgreSQL evaluates it on
     * the double it computed, so no text form of a score decides.
     *
     * @param  string  $score  the SQL expression holding a row's score
     * @return array{string, list<string>} the condition and its bound value
     */
    public function admits(string $score): array
    {
        return ["{$score} >= CAST(? AS float8)", [Text::double($this->scoreFloor)]];
    }
}
