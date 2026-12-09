<?php

namespace App\Imports;

use RuntimeException;

// A skip or a resume for an import that masking does not hold.
final class ImportNotHeld extends RuntimeException
{
    public const string CODE = 'import_not_held';
}
