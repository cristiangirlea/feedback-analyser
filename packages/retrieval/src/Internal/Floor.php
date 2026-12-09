<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

/**
 * @internal
 */
final class Floor
{
    /**
     * The one comparison every floor uses: at or above it is returned. PostgreSQL evaluates it on
     * the double it computed, so no text form of a score decides.
     *
     * @return array{string, list<string>} the condition and its bound value
     */
    public static function admits(string $score, float $floor): array
    {
        return ["{$score} >= CAST(? AS float8)", [Text::double($floor)]];
    }
}
