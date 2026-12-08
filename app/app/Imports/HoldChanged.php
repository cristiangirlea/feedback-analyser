<?php

namespace App\Imports;

use RuntimeException;

// A skip or a resume meant for a hold that has ended since, though another holds the import now.
final class HoldChanged extends RuntimeException
{
    public const string CODE = 'hold_changed';
}
