<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

enum DropReason: string
{
    case NoCitation = 'no_citation';
    case UnknownKey = 'unknown_key';
    case InvalidQuote = 'invalid_quote';
    case BlankClaim = 'blank_claim';
}
