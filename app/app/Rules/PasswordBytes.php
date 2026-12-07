<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** bcrypt reads the first 72 bytes only, so a longer password would be cut without notice. */
final class PasswordBytes implements ValidationRule
{
    public const int MAX = 72;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // bcrypt stops at a NUL byte, and PHP refuses to hash a password that holds one.
        if (is_string($value) && str_contains($value, chr(0))) {
            $fail('The :attribute must not contain a NUL character.');

            return;
        }

        if (is_string($value) && strlen($value) > self::MAX) {
            $fail('The :attribute must not be longer than '.self::MAX.' bytes; accented and non-Latin characters count as several.');
        }
    }
}
