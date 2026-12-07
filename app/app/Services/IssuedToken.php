<?php

namespace App\Services;

use App\Models\ApiToken;

/** A new token with its plain text, which exists only until the response is sent. */
final readonly class IssuedToken
{
    public function __construct(
        public ApiToken $token,
        public string $plainText,
    ) {}
}
