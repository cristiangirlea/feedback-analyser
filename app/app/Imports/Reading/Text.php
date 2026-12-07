<?php

namespace App\Imports\Reading;

/** What counts as readable text in an upload, and as the name of a column. */
final class Text
{
    // Strict UTF-8, and no NUL byte: the database could not hold one later.
    public static function isValid(string $bytes): bool
    {
        return ! str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8');
    }

    // Short, valid text without control characters. The same test for a name read from a file and one sent in a mapping.
    public static function isName(string $name): bool
    {
        return $name !== ''
            && self::isValid($name)
            && mb_strlen($name) <= Records::MAX_NAME_CHARS
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1;
    }
}
