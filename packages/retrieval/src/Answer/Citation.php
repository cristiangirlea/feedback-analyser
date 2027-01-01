<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

final readonly class Citation
{
    public function __construct(
        public int|string $key,
        #[\SensitiveParameter]
        public string $quote,
    ) {}
}
