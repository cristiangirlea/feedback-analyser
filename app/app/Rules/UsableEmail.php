<?php

namespace App\Rules;

use App\Support\EmailAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Refuses an address that is not valid UTF-8 or holds a control character, a NUL byte included. */
final class UsableEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && EmailAddress::normalise($value) === null) {
            $fail(EmailAddress::REFUSAL);
        }
    }
}
