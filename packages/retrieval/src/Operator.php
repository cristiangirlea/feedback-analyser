<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** The comparisons a scope filter may use. */
enum Operator: string
{
    case Equals = '=';
    case LessThan = '<';
    case AtMost = '<=';
    case GreaterThan = '>';
    case AtLeast = '>=';
    case In = 'in';
}
