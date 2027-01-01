<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

final readonly class Claim
{
    /** @param  list<Citation>  $citations */
    public function __construct(
        #[\SensitiveParameter]
        public string $text,
        #[\SensitiveParameter]
        public array $citations,
    ) {}
}
