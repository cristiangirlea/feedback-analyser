<?php

namespace App\Rules;

use App\Support\Secret;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Refuses display text that holds a token or an invitation secret, since lists show it to others. */
final class NoSecret implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match(Secret::ANYWHERE, $value) === 1) {
            $fail('The :attribute must not contain a token or an invitation secret.');
        }
    }
}
