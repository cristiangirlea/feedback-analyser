<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** How a search finds its candidates. */
enum Mode: string
{
    case Keyword = 'keyword';
}
