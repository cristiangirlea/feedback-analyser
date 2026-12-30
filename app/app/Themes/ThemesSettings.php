<?php

namespace App\Themes;

use App\Analyst\AnalystCalls;
use App\Bridge\BridgeCalls;
use Cron\CronExpression;

/**
 * Settings of the grouping stage that would make it fail later, refused when the app boots. The
 * messages name the settings, never their values.
 */
final class ThemesSettings
{
    public const int END_MARGIN_SECONDS = 3;

    /** @return list<string> */
    public static function namingProblems(int $task, int $seconds, int $timeout, int $request, int $retryAfter): array
    {
        $problems = [];
        if ($task < 100 || $task > 298000) {
            $problems[] = 'THEMES_NAME_TASK_TIMEOUT_MS must be between 100 and 298000.';
        }
        if ($seconds < 1 || $timeout <= $seconds || ($timeout - $seconds - self::END_MARGIN_SECONDS - BridgeCalls::MARGIN) * 1000 < $request + $task + AnalystCalls::POLL_MARGIN_MS + 100) {
            $problems[] = 'THEMES_NAME_JOB_SECONDS must be positive and THEMES_NAME_JOB_TIMEOUT must leave time for a full request.';
        }
        if ($timeout >= $retryAfter) {
            $problems[] = 'QUEUE_RETRY_AFTER must be more than THEMES_NAME_JOB_TIMEOUT.';
        }

        return $problems;
    }

    public const array ENGINES = ['plain', 'standard', 'own'];

    /**
     * @return list<string>
     */
    public static function problems(string $engine, float $bound, int $minGroupSize, int $groups, string $cron, int $taskTimeoutMs, int $jobSeconds, int $jobTimeout, int $requestTimeoutMs, int $retryAfter): array
    {
        $problems = [];

        if (! in_array($engine, self::ENGINES, true)) {
            $problems[] = 'THEMES_ENGINE must be one of '.implode(', ', self::ENGINES).'.';
        }

        if (! is_finite($bound) || $bound <= 0.0 || $bound >= 2.0) {
            $problems[] = 'THEMES_BOUND must lie between 0 and 2.';
        }

        if ($minGroupSize < 1 || $minGroupSize > 1000) {
            $problems[] = 'THEMES_MIN_GROUP_SIZE must be between 1 and 1000.';
        }

        if ($groups < 1 || $groups > 1000) {
            $problems[] = 'THEMES_GROUPS must be between 1 and 1000.';
        }

        if (! CronExpression::isValidExpression($cron)) {
            $problems[] = 'THEMES_GROUP_CRON must be a cron expression.';
        }

        // The analyst's protocol takes 100 to 300000; the wait allows two seconds past its deadline.
        if ($taskTimeoutMs < 100 || $taskTimeoutMs > 298000) {
            $problems[] = 'THEMES_TASK_TIMEOUT_MS must be between 100 and 298000.';
        }

        if ($requestTimeoutMs < 1 || $requestTimeoutMs > 300000) {
            $problems[] = 'ANALYST_REQUEST_TIMEOUT_MS must be between 1 and 300000.';
        }

        // A run must still be able to wait out one call it starts just before its time is up.
        if (($jobTimeout - $jobSeconds - self::END_MARGIN_SECONDS - BridgeCalls::MARGIN) * 1000 < $requestTimeoutMs + $taskTimeoutMs + AnalystCalls::POLL_MARGIN_MS + 100 || $jobSeconds < 1) {
            $problems[] = 'THEMES_JOB_TIMEOUT must be at least THEMES_JOB_SECONDS plus THEMES_TASK_TIMEOUT_MS plus ANALYST_REQUEST_TIMEOUT_MS plus '.(AnalystCalls::POLL_MARGIN_MS + 100 + (int) ((self::END_MARGIN_SECONDS + BridgeCalls::MARGIN) * 1000)).' ms.';
        }

        if ($retryAfter <= $jobTimeout) {
            $problems[] = 'QUEUE_RETRY_AFTER must be more than THEMES_JOB_TIMEOUT, or a second worker takes up a grouping run that is still going.';
        }

        return $problems;
    }
}
