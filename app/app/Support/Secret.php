<?php

namespace App\Support;

use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The shape shared by API tokens, run tokens and invitation secrets: `<marker>_<prefix>_<secret>`.
 * The prefix finds the row; the SHA-256 of the whole string proves the secret.
 */
final class Secret
{
    public const string TOKEN = 'fba';

    public const string RUN = 'fbr';

    public const string INVITATION = 'fbi';

    public const int PREFIX_LENGTH = 12;

    public const int SECRET_LENGTH = 48;

    // Any secret of ours inside a longer text; the first group is the part that may be shown.
    public const string ANYWHERE = '/(fb[air]_[a-z0-9]{12})_[A-Za-z0-9]{48}/';

    // Compared against when no row matches, so a miss costs the same as a hit.
    public const string NO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @return array{prefix: string, plainText: string, hash: string}
     */
    public static function generate(string $marker): array
    {
        $prefix = Str::lower(Str::random(self::PREFIX_LENGTH));
        $plainText = $marker.'_'.$prefix.'_'.Str::random(self::SECRET_LENGTH);

        return ['prefix' => $prefix, 'plainText' => $plainText, 'hash' => self::hash($plainText)];
    }

    // The prefix of a well-formed secret of the given kind, or null.
    public static function prefixOf(string $marker, #[SensitiveParameter] mixed $plainText): ?string
    {
        if (! is_string($plainText)) {
            return null;
        }

        $pattern = '/\A'.$marker.'_([a-z0-9]{12})_[A-Za-z0-9]{48}\z/';

        return preg_match($pattern, $plainText, $matches) === 1 ? $matches[1] : null;
    }

    public static function matches(?string $knownHash, #[SensitiveParameter] string $plainText): bool
    {
        $same = hash_equals($knownHash ?? self::NO_HASH, self::hash($plainText));

        return $knownHash !== null && $same;
    }

    public static function hash(#[SensitiveParameter] string $plainText): string
    {
        return hash('sha256', $plainText);
    }
}
