<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use Citable\Retrieval\Internal\CorpusShape;
use Citable\Retrieval\Internal\Identifier;
use Citable\Retrieval\Ranking\RankingVersion;

/** Helps a host keep its search-vector column in step with a ranking version. */
final class SearchVector
{
    /**
     * The SQL expression for the corpus's search vector under the version's text search
     * configuration, for a generated column or a trigger in the host's own migration.
     */
    public static function expression(Corpus $corpus, RankingVersion $version): string
    {
        $shape = CorpusShape::of($corpus);
        // The name was checked as a plain identifier, so it is safe inside the literal.
        $config = "'".trim(Identifier::quote($version->textSearchConfig), '"')."'::regconfig";

        if ($shape->weightedFields === []) {
            return "to_tsvector({$config}, coalesce({$shape->text}, ''))";
        }

        $parts = [];
        foreach ($shape->weightedFields as $column => $label) {
            $parts[] = "setweight(to_tsvector({$config}, coalesce({$column}, '')), '{$label}')";
        }

        return implode(' || ', $parts);
    }
}
