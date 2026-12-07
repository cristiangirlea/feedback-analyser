<?php

namespace App\Jobs;

use Throwable;
use WeakMap;

/**
 * Remembers which exceptions came out of a job, and of which job. Such an exception is logged
 * as the two class names and nothing else: its message, and a statement or its values, can
 * hold what a customer wrote.
 */
final class JobFailures
{
    /** @var WeakMap<Throwable, string> */
    private WeakMap $jobs;

    public function __construct()
    {
        $this->jobs = new WeakMap;
    }

    public function note(Throwable $e, string $jobClass): void
    {
        $this->jobs[$e] = self::className($jobClass);
    }

    // The class of the job the exception came out of, or null for any other exception.
    public function jobOf(Throwable $e): ?string
    {
        return $this->jobs[$e] ?? null;
    }

    // A class name, or "unknown" for anything that is not shaped like one.
    public static function className(string $name): string
    {
        return preg_match('/\A[A-Za-z0-9_\\\\]{1,255}\z/', $name) === 1 ? $name : 'unknown';
    }
}
