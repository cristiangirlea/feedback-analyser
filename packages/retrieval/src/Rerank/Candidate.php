<?php

declare(strict_types=1);

namespace Citable\Retrieval\Rerank;

/** One row to rerank: its key and the corpus's text column for it. */
final readonly class Candidate
{
    public function __construct(
        public int|string $key,
        #[\SensitiveParameter]
        public string $text,
    ) {}
}
