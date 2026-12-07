<?php

namespace App\Rules;

use App\Support\EmailAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an address that is not valid UTF-8, holds a control character (a NUL byte included),
 * or is too long once normalised. No other rule limits the length of an address.
 */
final class UsableEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $refusal = is_string($value) ? EmailAddress::refusal($value) : null;

        if ($refusal !== null) {
            $fail($refusal);
        }
    }
}
