<?php

namespace App\Masking;

/**
 * What the Masker keeps of one row's work at the bridge, by batch: the job the bridge accepted for
 * a batch still in flight, or the checked answer of a batch done (the model the bridge named, and
 * its spans by offset, label, source and score, never text), and the next number for a key never
 * sent before.
 *
 * @phpstan-type Span array{start: int, end: int, label: string, source: string, score: float, model: string}
 * @phpstan-type Checkpoint array{model: string, spans: list<list<Span>>}
 */
interface Submissions
{
    // The row's next submission number, saved before it is used; null when the row may no longer be sent.
    public function next(): ?int;

    // The job the bridge accepted for the batch, in this run or an earlier one, if any.
    public function job(string $batch): ?string;

    // Saves the job the bridge accepted for the batch, as soon as it answers.
    public function accepted(string $batch, string $jobId): void;

    // Forgets the batch's job or answer: it is gone, or ended in a way that says nothing about the row.
    public function drop(string $batch): void;

    /**
     * Saves the checked answer of the batch in place of its job, and forgets in the same write
     * every answer saved under another model's name: a row's answers carry one name.
     *
     * @param  string  $model  the model the bridge named in that answer
     * @param  list<list<Span>>  $spans  the spans of each text of the batch, in order
     */
    public function done(string $batch, string $model, array $spans): void;

    /**
     * The saved answer of the batch, as done() was given it; null when there is none.
     *
     * @return Checkpoint|null
     */
    public function answer(string $batch): ?array;

    /**
     * Forgets every batch not named, job or answer: work for other settings or other texts.
     *
     * @param  list<string>  $batches
     */
    public function keep(array $batches): void;
}
