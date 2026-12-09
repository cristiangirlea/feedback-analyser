<?php

namespace Tests\Support;

use App\Masking\Submissions;
use Closure;

/**
 * A row's submissions kept in memory, for the Masker called alone: the numbers count up from one
 * and the accepted jobs stay until the Masker drops them or the test forgets them.
 */
final class MemorySubmissions implements Submissions
{
    public int $number = 0;

    /** @var array<string, string> */
    public array $jobs = [];

    // Runs before each number is given, as a wait for a lock would.
    public function __construct(private readonly ?Closure $beforeNext = null) {}

    public function next(): ?int
    {
        if ($this->beforeNext !== null) {
            ($this->beforeNext)();
        }

        return ++$this->number;
    }

    public function job(string $batch): ?string
    {
        return $this->jobs[$batch] ?? null;
    }

    public function accepted(string $batch, string $jobId): void
    {
        $this->jobs[$batch] = $jobId;
    }

    public function drop(string $batch): void
    {
        unset($this->jobs[$batch]);
    }
}
