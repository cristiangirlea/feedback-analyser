<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Hit;
use UnexpectedValueException;

/**
 * Reads the rows the search statements return, under any fetch mode.
 *
 * @internal
 */
final class Row
{
    /**
     * @return array<array-key, mixed>
     */
    public static function values(mixed $row): array
    {
        // A host may have set the connection to fetch arrays instead of objects.
        return is_array($row) ? $row : (is_object($row) ? get_object_vars($row) : []);
    }

    /**
     * The hit of a row with its rank, or null for the row a statement returns when nothing passed.
     *
     * @param  array<array-key, mixed>  $values
     * @return array{int, Hit}|null
     */
    public static function hit(array $values): ?array
    {
        $key = $values['key'] ?? null;
        $score = $values['score'] ?? null;
        if ((! is_int($key) && ! is_string($key)) || ! is_string($score)) {
            return null;
        }
        $excerpt = $values['excerpt'] ?? '';

        return [self::int($values['rank'] ?? 0), new Hit($key, self::double($score), is_string($excerpt) ? $excerpt : '')];
    }

    /**
     * @param  list<array{int, Hit}>  $ranked
     * @return list<Hit>
     */
    public static function inRankOrder(array $ranked): array
    {
        usort($ranked, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn (array $pair): Hit => $pair[1], $ranked);
    }

    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    // The score arrives as the eight bytes of the double in hex, so no output setting can round it.
    private static function double(string $hex): float
    {
        $bytes = strlen($hex) === 16 && ctype_xdigit($hex) ? hex2bin($hex) : false;
        $parts = $bytes === false ? false : unpack('E', $bytes);
        if ($parts === false || ! is_float($parts[1] ?? null)) {
            throw new UnexpectedValueException('PostgreSQL returned a score in an unexpected form.');
        }

        return $parts[1];
    }
}
