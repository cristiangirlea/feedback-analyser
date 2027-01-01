<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

final readonly class WrittenAnswer
{
    public const int MAX_CLAIMS = 100;

    public const int MAX_CITATIONS_PER_CLAIM = 32;

    public const int MAX_CLAIM_LENGTH = 4096;

    public const int MAX_QUOTE_LENGTH = 2048;

    /**
     * @param  string  $writer  the writer's name and version as one string
     * @param  list<Claim>  $claims
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $writer,
        #[\SensitiveParameter]
        public array $claims,
    ) {}
}
