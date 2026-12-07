<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

/** The ranking versions that come with the package. */
final class ShippedRankings
{
    public const string KEYWORD_ENGLISH_V1 = 'keyword-en-v1';

    /**
     * English word forms and stop words, PostgreSQL's usual field weights, scores damped by the
     * logarithm of the text length, any word may match, and a term found in more than half of a
     * scope of 25 rows or more is dropped.
     */
    public static function keywordEnglishV1(): RankingVersion
    {
        return new RankingVersion(
            name: self::KEYWORD_ENGLISH_V1,
            scoreFloor: 0.01,
            textSearchConfig: 'english',
            weights: new Weights(a: 1.0, b: 0.4, c: 0.2, d: 0.1),
            normalisation: 1,
            querySyntax: QuerySyntax::Words,
            maxTerms: 32,
            commonTermShare: 0.5,
            commonTermMinRows: 25,
        );
    }
}
