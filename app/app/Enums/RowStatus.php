<?php

namespace App\Enums;

/** What became of one line of an upload. */
enum RowStatus: string
{
    case Pending = 'pending';
    case Stored = 'stored';
    case Duplicate = 'duplicate';
    case Quarantined = 'quarantined';
}
