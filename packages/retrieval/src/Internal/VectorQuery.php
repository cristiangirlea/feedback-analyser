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
    /**
     * @param  non-empty-list<float>  $values
     */
    private function __construct(
        public array $values,
    ) {}

    public static function of(?QueryVector $vector, VectorRankingVersion $version, CorpusShape $corpus): self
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
        foreach ($given as $value) {
            if (! is_float($value) && ! is_int($value)) {
                throw new InvalidVector('A query vector holds floats and integers only.');
            }
            // pgvector keeps single precision: a value is checked as it will be stored.
            $single = self::single((float) $value);
            if (! is_finite($single)) {
                throw new InvalidVector('A query vector value must be finite in single precision.');
            }
            // pgvector sums the squares in single precision too, so its cosine sees this length.
            $norm = self::single($norm + self::single($single * $single));
            $values[] = $single;
        }
        if ($values === [] || $norm === 0.0) {
            throw new InvalidVector('A query vector of zeros, or of values too small to measure, has no direction to compare by cosine.');
        }
        if (! is_finite($norm)) {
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
