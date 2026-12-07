<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

/**
 * @internal
 */
final class Text
{
    /** True for text PostgreSQL receives unchanged: the driver cuts a string at a NUL character. */
    public static function storable(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0");
    }

    /** A double as text that reads back as the same double; a plain cast keeps 14 digits only. */
    public static function double(float $value): string
    {
        return sprintf('%.17e', $value);
    }
}
