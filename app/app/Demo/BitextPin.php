<?php

namespace App\Demo;

/**
 * The file the demo seed accepts, by size and SHA-256. The container makes it from the pinned
 * constants; nothing outside code (no option, no setting) can give another.
 */
final readonly class BitextPin
{
    public function __construct(
        public int $bytes = BitextSample::PINNED_BYTES,
        public string $sha256 = BitextSample::PINNED_SHA256,
    ) {}
}
