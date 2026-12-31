<?php

namespace App\Services;

use App\Models\AgentRunToken;

final readonly class IssuedRunToken
{
    public function __construct(
        public AgentRunToken $token,
        public string $plainText,
    ) {}
}
