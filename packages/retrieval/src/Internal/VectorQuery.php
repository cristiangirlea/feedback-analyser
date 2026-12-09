<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\VectorRankingVersion;

/**
 * A query vector checked against a vector ranking version and a corpus, as the single-precision
 * values pgvector stores.
 *
 * @internal
 */
final readonly class VectorQuery
{
    /** The largest finite single-precision value. */
    private const float SINGLE_MAX = 3.4028234663852886e38;

    /**
     * @param  non-empty-list<float>  $values
     */
    private function __construct(
        public array $values,
    ) {}

    public static function of(#[\SensitiveParameter] ?QueryVector $vector, VectorRankingVersion $version, CorpusShape $corpus): self
    {
        if ($corpus->vectorDimensions !== $version->dimensions) {
            throw new InvalidCorpus("Corpus {$corpus->name} stores vectors of another dimension count than ranking {$version->name} names.");
        }
        if ($vector === null) {
            throw new InvalidVector('A vector or fused search needs the query vector.');
        }
        if ($vector->model !== $version->model) {
            throw new InvalidVector("The query vector comes from another model than ranking {$version->name} names.");
        }
        $given = $vector->values;
        if (! array_is_list($given) || count($given) !== $version->dimensions) {
            throw new InvalidVector("Ranking {$version->name} takes a list of {$version->dimensions} values.");
        }

        $values = [];
        $norm = 0.0;
        $measurable = false;
        foreach ($given as $value) {
            if (! is_float($value) && ! is_int($value)) {
                throw new InvalidVector('A query vector holds floats and integers only.');
            }
            // pgvector keeps single precision: a value is checked as it will be stored.
            $single = self::single((float) $value);
            if (! is_finite($single)) {
                throw new InvalidVector('A query vector value must be finite in single precision.');
            }
            // pgvector's single-precision sum of squares is zero only when every square is.
            $measurable = $measurable || self::single($single * $single) > 0.0;
            // Exact enough in double precision, whatever order pgvector adds the squares in.
            $norm += $single * $single;
            $values[] = $single;
        }
        if ($values === [] || ! $measurable) {
            throw new InvalidVector('A query vector of zeros, or of values too small to measure, has no direction to compare by cosine.');
        }
        // Each single-precision step may round up by 2^-24, so the sum may grow by count * 2^-23 at most.
        if ($norm * (1.0 + count($values) * 2 ** -23) >= self::SINGLE_MAX) {
            throw new InvalidVector('A query vector whose length overflows single precision cannot be compared by cosine.');
        }

        return new self($values);
    }

    private static function single(float $value): float
    {
        if (! is_finite($value)) {
            return $value;
        }
        $parts = unpack('g', pack('g', $value));

        return is_array($parts) && is_float($parts[1] ?? null) ? $parts[1] : NAN;
    }
}
