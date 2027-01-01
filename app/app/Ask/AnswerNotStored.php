<?php

namespace App\Ask;

use RuntimeException;

final class AnswerNotStored extends RuntimeException
{
    public function __construct(public readonly ?string $sqlState = null)
    {
        parent::__construct('The answer could not be stored.');
    }
}
