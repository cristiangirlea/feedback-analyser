<?php

namespace App\Imports\Reading;

use App\Imports\UploadUnavailable;
use Generator;

/** The records of one file, in file order, read as a stream from the start or from a place an earlier read reported. */
interface Records
{
    /**
     * The longest name a column may have. Names are structure: they are stored in a mapping and
     * shown, so a longer one, which is more likely a sentence than a name, refuses the file.
     */
    public const int MAX_NAME_CHARS = 64;

    /**
     * @return Generator<int, Record>
     *
     * @throws UploadUnavailable when the file as a whole cannot be read
     */
    public function records(): Generator;
}
