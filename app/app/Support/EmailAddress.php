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
    public const int MAX_LENGTH = 255;

    public const string REFUSAL = 'The email must be valid text without control characters.';

    public const string TOO_LONG = 'The email must not be longer than 255 characters.';

    // Spaces of every kind and the invisible characters people paste by accident; no control character.
    private const string PADDING = '\p{Z}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{200B}-\x{200F}'
        .'\x{2060}-\x{2064}\x{206A}-\x{206F}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}-\x{1D17A}\x{E0020}';

    /**
     * Without surrounding white space, lower-cased; null for anything two layers could read
     * differently: text that is not UTF-8, or that still holds a NUL byte or any other control
     * character, at either end included. Any limit on length applies to this value.
     */
    public static function normalise(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $trimmed = preg_replace('/^['.self::PADDING.']+|['.self::PADDING.']+$/u', '', $value);

        if ($trimmed === null || preg_match('/\p{Cc}/u', $trimmed) !== 0) {
            return null;
        }

        return Str::lower($trimmed);
    }

    /**
     * Why an address cannot be used, or null when it can. The one place its text and length are judged.
     */
    public static function refusal(mixed $value): ?string
    {
        $address = self::normalise($value);

        return match (true) {
            $address === null => self::REFUSAL,
            mb_strlen($address) > self::MAX_LENGTH => self::TOO_LONG,
            default => null,
        };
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

        $refusal = self::refusal($given);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['email' => [$refusal]]);
        }

        return (string) self::normalise($given);
    }
}
