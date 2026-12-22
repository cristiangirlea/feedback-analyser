<?php

namespace App\Segmentation;

// One sentence or clause of a text. Offsets are Unicode code points; the end is exclusive.
final readonly class Segment
{
    public function __construct(
        public int $ordinal,
        public int $start,
        public int $end,
        public string $text,
    ) {}
}
