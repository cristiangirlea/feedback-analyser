<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An email address as the one value every part agrees on. The rate limiter's key and the
 * database lookup are both built from what this returns, so they cannot name different accounts.
 */
final class EmailAddress
{
    public const string REFUSAL = 'The email must be valid text without control characters.';

    /**
     * Lower-cased, without surrounding spaces; null for anything two layers could read differently:
     * text that is not UTF-8, or that holds a NUL byte or any other control character.
     */
    public static function normalise(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) !== 0) {
            return null;
        }

        return Str::lower(trim($value, ' '));
    }

    /**
     * The address in a request body: '' when there is none to speak of (validation says so
     * later), and a field error at once when there is one that cannot be used.
     *
     * @param  array<array-key, mixed>  $body
     */
    public static function fromBody(array $body): string
    {
        $given = $body['email'] ?? null;

        if (! is_string($given)) {
            return '';
        }

        return self::normalise($given) ?? throw ValidationException::withMessages(['email' => [self::REFUSAL]]);
    }
}
