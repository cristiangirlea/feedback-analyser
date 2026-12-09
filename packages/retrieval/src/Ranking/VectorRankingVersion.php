<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

use Citable\Retrieval\Exceptions\InvalidRanking;
use Citable\Retrieval\Internal\Floor;
use Citable\Retrieval\Internal\Text;

/**
 * One immutable definition of the vector ranking. A change to any value is a new version with a
 * new name, so a stored name always means the same ranking, including the model its vectors
 * come from.
 *
 * A row's score is its similarity to the query vector: 1 minus pgvector's cosine distance.
 */
final readonly class VectorRankingVersion
{
    /** pgvector's limit for a vector column. */
    public const int MAX_DIMENSIONS = 16000;

    public const int MAX_MODEL_LENGTH = 255;

    /**
     * @param  string  $name  lower-case letters, digits, dots, dashes and underscores
     * @param  string  $model  the identity of the model every query vector and stored vector comes from, a name and a version or hash as one string
     * @param  int  $dimensions  the number of values in every vector
     * @param  float  $similarityFloor  a row whose similarity is at or above it is returned
     */
    public function __construct(
        public string $name,
        public string $model,
        public int $dimensions,
        public float $similarityFloor,
        public Distance $distance = Distance::Cosine,
    ) {
        if (preg_match(RankingVersion::NAME_PATTERN, $name) !== 1) {
            throw new InvalidRanking('A ranking version name is 1 to 64 lower-case letters, digits, dots, dashes or underscores.');
        }
        if ($model === '' || ! Text::storable($model) || preg_match('/\p{Cc}/u', $model) === 1 || mb_strlen($model, 'UTF-8') > self::MAX_MODEL_LENGTH) {
            throw new InvalidRanking("Ranking {$name}: the model identity is 1 to ".self::MAX_MODEL_LENGTH.' characters of text without control characters.');
        }
        if ($dimensions < 1 || $dimensions > self::MAX_DIMENSIONS) {
            throw new InvalidRanking("Ranking {$name}: the dimension count must be between 1 and ".self::MAX_DIMENSIONS.'.');
        }
        if (! is_finite($similarityFloor) || $similarityFloor < -1.0 || $similarityFloor > 1.0) {
            throw new InvalidRanking("Ranking {$name}: the similarity floor must be a finite number between -1 and 1.");
        }
    }

    /**
     * The same comparison the keyword floor uses: a similarity at or above the floor is returned.
     *
     * @param  string  $similarity  the SQL expression holding a row's similarity
     * @return array{string, list<string>} the condition and its bound value
     */
    public function admits(string $similarity): array
    {
        return Floor::admits($similarity, $this->similarityFloor);
    }
}
