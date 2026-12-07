<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

/** How a ranking version turns the user's text into search terms. */
enum QuerySyntax: string
{
    /**
     * The text is cut at every character that is not a letter, a digit or a combining mark; a
     * mark stays inside its word, so a decomposed accent does not cut a word in two. Each word
     * is one term and any term may match, so punctuation never joins words and no operator
     * survives.
     */
    case Words = 'words';

    /**
     * The words of a query, in order, without repeats.
     *
     * @return list<string>
     */
    public function words(string $query): array
    {
        $words = match ($this) {
            self::Words => preg_split('/[^\p{L}\p{M}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY),
        };

        return $words === false ? [] : array_values(array_unique($words));
    }

    /** The PostgreSQL function that parses one term; it takes the text as data, never as syntax. */
    public function builder(): string
    {
        return match ($this) {
            self::Words => 'plainto_tsquery',
        };
    }
}
