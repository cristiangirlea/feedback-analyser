<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

final readonly class DroppedClaim
{
    public function __construct(
        #[\SensitiveParameter]
        public Claim $claim,
        public DropReason $reason,
    ) {}
}
