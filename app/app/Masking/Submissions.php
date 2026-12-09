<?php

namespace App\Masking;

/**
 * What the Masker keeps of one row's submissions to the bridge: the next number for a key never
 * sent before, and the job the bridge accepted for each batch of the row, so work it took on is
 * read again rather than sent again.
 */
interface Submissions
{
    // The row's next submission number, saved before it is used; null when the row may no longer be sent.
    public function next(): ?int;

    // The job the bridge accepted for the batch, in this run or an earlier one, if any.
    public function job(string $batch): ?string;

    // Saves the job the bridge accepted for the batch, as soon as it answers.
    public function accepted(string $batch, string $jobId): void;

    // Forgets the batch's job: it is gone, or ended without an answer.
    public function drop(string $batch): void;
}
