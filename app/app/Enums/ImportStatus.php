<?php

namespace App\Enums;

/** Where an import stands. The upload is kept until it is finished, or for a day after it failed. */
enum ImportStatus: string
{
    // The file is on the private disk and no mapping was chosen for it yet.
    case Uploaded = 'uploaded';
    case Queued = 'queued';
    case Running = 'running';
    // Every line has its row; the rows that are pending wait for masking.
    case Parsed = 'parsed';
    case Finished = 'finished';
    case Failed = 'failed';

    public function hasEnded(): bool
    {
        return $this === self::Finished || $this === self::Failed;
    }
}
