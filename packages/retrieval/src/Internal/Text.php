<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

/**
 * @internal
 */
final class Text
{
    /** True for text PostgreSQL receives unchanged: the driver cuts a string at a NUL character. */
    public static function storable(#[\SensitiveParameter] string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0");
    }

    public static function blank(#[\SensitiveParameter] string $text): bool
    {
        return preg_match('/\A[\s\p{Z}\p{Cc}]*\z/u', $text) === 1;
    }

    public static function validName(#[\SensitiveParameter] string $name): bool
    {
        return $name !== '' && self::storable($name) && preg_match('/\p{Cc}/u', $name) !== 1 && mb_strlen($name, 'UTF-8') <= 255;
    }

    /** A double as text that reads back as the same double; a plain cast keeps 14 digits only. */
    public static function double(float $value): string
    {
        return sprintf('%.17e', $value);
    }
}
