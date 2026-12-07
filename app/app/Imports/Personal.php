<?php

namespace App\Imports;

/**
 * A rough test for values that must not be stored as they are: an email address, a phone
 * number, or free text. It guards the fields that skip masking (labels, the external id); it
 * is no masking and finds only the obvious.
 */
final class Personal
{
    // A label is a short category; anything longer is dropped.
    public const int MAX_LABEL_CHARS = 100;

    public const int MAX_EXTERNAL_ID_CHARS = 255;

    private const int FREE_TEXT_WORDS = 4;

    public static function looksPersonal(string $value): bool
    {
        if (preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+/u', $value) === 1) {
            return true;
        }

        // Three groups of digits are a date, whatever separates them.
        if (preg_match('/^\d{1,4}[-\/.]\d{1,2}[-\/.]\d{1,4}$/', $value) === 1) {
            return false;
        }

        // Digits written the way a phone number is: with a plus sign or with separators. A plain run of digits is an id.
        return preg_match('/^\+?[\d\s().\/-]{7,24}$/', $value) === 1
            && preg_match('/[+\s().\/-]/', $value) === 1
            && preg_match_all('/\d/', $value) >= 7;
    }

    public static function looksLikeFreeText(string $value): bool
    {
        return count(preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []) >= self::FREE_TEXT_WORDS;
    }

    public static function label(string $value): ?string
    {
        return self::keep($value, self::MAX_LABEL_CHARS);
    }

    public static function externalId(string $value): ?string
    {
        return self::keep($value, self::MAX_EXTERNAL_ID_CHARS);
    }

    // The value, or nothing when it is empty, too long or looks personal.
    private static function keep(string $value, int $maxChars): ?string
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > $maxChars || self::looksPersonal($value) || self::looksLikeFreeText($value)) {
            return null;
        }

        return $value;
    }
}
