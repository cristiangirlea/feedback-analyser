<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

enum AnswerOutcome: string
{
    case Answered = 'answered';
    case NothingFound = 'nothing_found';
    case BelowThreshold = 'below_threshold';
    case NoClaims = 'no_claims';
}
