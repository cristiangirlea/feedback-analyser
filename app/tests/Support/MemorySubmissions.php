<?php

namespace Tests\Support;

use App\Masking\Submissions;
use Closure;

/**
 * A row's submissions kept in memory, for the Masker called alone: the numbers count up from one,
 * and the accepted jobs and the saved answers stay until the Masker replaces them or the test
 * forgets them.
 *
 * @phpstan-import-type Checkpoint from Submissions
 * @phpstan-import-type Flight from Submissions
 */
final class MemorySubmissions implements Submissions
{
    public int $number = 0;

    /** @var array<string, Flight> */
    public array $jobs = [];

    /** @var array<string, Checkpoint> */
    public array $answers = [];

    public bool $alone = false;

    // Runs before each number is given, as a wait for a lock would.
    public function __construct(private readonly ?Closure $beforeNext = null) {}

    public function next(): ?int
    {
        if ($this->beforeNext !== null) {
            ($this->beforeNext)();
        }

        return ++$this->number;
    }

    public function saved(): array
    {
        return $this->jobs + $this->answers;
    }

    public function accepted(string $segment, string $jobId, int $count, int $offset, int $total): void
    {
        $this->jobs[$segment] = ['job' => $jobId, 'count' => $count, 'offset' => $offset, 'total' => $total];
    }

    public function drop(string $batch): void
    {
        unset($this->jobs[$batch], $this->answers[$batch]);
    }

    public function alone(): bool
    {
        return $this->alone;
    }

    public function goAlone(string $segment): void
    {
        unset($this->jobs[$segment], $this->answers[$segment]);
        $this->alone = true;
    }

    public function endAlone(): void
    {
        $this->alone = false;
    }

    public function done(string $batch, string $model, array $spans): void
    {
        unset($this->jobs[$batch]);
        $this->answers = array_filter($this->answers, fn (array $answer): bool => $answer['model'] === $model);
        $this->answers[$batch] = ['model' => $model, 'spans' => $spans];
    }

    public function keep(array $batches): void
    {
        $this->jobs = array_intersect_key($this->jobs, array_flip($batches));
        $this->answers = array_intersect_key($this->answers, array_flip($batches));
    }

    // Kept: these stand for the row's column, which a later run reads again.
    public function settled(): void {}
}
