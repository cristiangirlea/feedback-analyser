<?php

namespace App\Masking;

use RuntimeException;

// A text the splitter cannot cut on a grapheme boundary within the limit. Its message never holds the text.
final class UnsplittableText extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A grapheme of the text is longer than one piece may be.');
    }
}
