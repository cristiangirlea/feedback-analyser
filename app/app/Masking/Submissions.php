<?php

namespace App\Masking;

/**
 * What the Masker keeps of one row's work at the bridge, by segment: a run of the row's texts
 * that went to the bridge in one job, named by where it starts in the row and a fingerprint. For
 * a segment in flight, the job the bridge accepted and where the segment sits among that job's
 * texts (a job may carry other rows' texts too); for a segment done, the checked answer (the
 * model the bridge named, and its spans by offset, label, source and score, never text). And the
 * next number for a key never sent before.
 *
 * @phpstan-type Span array{start: int, end: int, label: string, source: string, score: float, model: string}
 * @phpstan-type Checkpoint array{model: string, spans: list<list<Span>>}
 * @phpstan-type Flight array{job: string, count: int, offset: int, total: int}
 */
interface Submissions
{
    // The row's next submission number, saved before it is used; null when the row may no longer be sent.
    public function next(): ?int;

    /**
     * Every segment saved for the row, in flight or done, by name.
     *
     * @return array<string, Flight|Checkpoint>
     */
    public function saved(): array;

    /**
     * Saves the job the bridge accepted for the segment, as soon as it answers.
     *
     * @param  int  $count  the segment's texts
     * @param  int  $offset  where the segment's first text is among the job's
     * @param  int  $total  the job's texts
     */
    public function accepted(string $segment, string $jobId, int $count, int $offset, int $total): void;

    // Forgets the segment's job or answer: it is gone, or ended in a way that says nothing about the row.
    public function drop(string $segment): void;

    // Whether the row's texts still to answer each go in a job of their own, since a job it shared with other rows failed.
    public function alone(): bool;

    // Forgets the segment's job of several rows, which failed, and in the same write sends the row's texts alone from now on, on later runs too.
    public function goAlone(string $segment): void;

    // Every text of the row is answered: later texts may share jobs again.
    public function endAlone(): void;

    /**
     * Saves the checked answer of the segment in place of its job, and forgets in the same write
     * every answer saved under another model's name: a row's answers carry one name.
     *
     * @param  string  $model  the model the bridge named in that answer
     * @param  list<list<Span>>  $spans  the spans of each text of the segment, in order
     */
    public function done(string $segment, string $model, array $spans): void;

    /**
     * Forgets every segment not named, job or answer: work for other settings or other texts.
     *
     * @param  list<string>  $segments
     */
    public function keep(array $segments): void;

    // The row's outcome is written: nothing of its segments is read through this again, so what is held of them in memory may go.
    public function settled(): void;
}
