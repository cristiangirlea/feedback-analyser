<?php

// The grouping stage: what it asks of the analyst, and when. The analyst's address and token are
// in config/analyst.php; the waits between retries of a busy or unreachable service are the
// masking stage's (MASK_RETRIES, MASK_RETRY_BASE_MS, MASK_RETRY_MAX_MS).
return [

    // The themes package's engine for new groups: plain (k-means), standard or own. Sent with each request.
    'engine' => (string) env('THEMES_ENGINE', 'plain'),

    // The one cosine distance bound, for joining an existing theme and for new groups; tuned on public messages (eval/themes).
    'bound' => (float) env('THEMES_BOUND', 0.3),

    // The fewest segments of a new theme.
    'min_group_size' => (int) env('THEMES_MIN_GROUP_SIZE', 3),

    // The most new themes the plain engine can make in one request.
    'groups' => (int) env('THEMES_GROUPS', 8),

    // When the scheduled run groups the unassigned segments of every workspace (cron, UTC).
    'schedule' => (string) env('THEMES_GROUP_CRON', '30 2 * * *'),

    // The analyst's deadline for one request, queue time included.
    'task_timeout_ms' => (int) env('THEMES_TASK_TIMEOUT_MS', 30000),

    // How long one run of the job starts new requests, and when the worker ends it.
    'job_seconds' => (int) env('THEMES_JOB_SECONDS', 40),
    'job_timeout' => (int) env('THEMES_JOB_TIMEOUT', 85),

    'name_task_timeout_ms' => (int) env('THEMES_NAME_TASK_TIMEOUT_MS', 60000),
    'name_job_seconds' => (int) env('THEMES_NAME_JOB_SECONDS', 5),
    'name_job_timeout' => (int) env('THEMES_NAME_JOB_TIMEOUT', 75),

];
