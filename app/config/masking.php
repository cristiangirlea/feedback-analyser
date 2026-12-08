<?php

use Composer\InstalledVersions;

// The masking stage: what it asks of the bridge and how long it waits. The bridge's address,
// token and request timeout are its own provider's settings (BRIDGE_URL, BRIDGE_TOKEN,
// BRIDGE_REQUEST_TIMEOUT_MS). Times are milliseconds unless the name says otherwise.
return [

    // The bridge masks at most this many characters (code points) of one text; a longer comment is split at sentences.
    'max_text_chars' => (int) env('MASK_MAX_TEXT_CHARS', 8192),

    // What the bridge's model looks for besides its rules. Organisations and places are left in by default.
    'entities' => array_values(array_filter(array_map('trim', explode(',', (string) env('MASK_ENTITIES', 'PER'))))),

    'min_score' => (float) env('MASK_MIN_SCORE', 0.85),

    // The bridge's deadline for one text, queue time included.
    'task_timeout_ms' => (int) env('MASK_TASK_TIMEOUT_MS', 20000),

    // Pending rows read from the upload in one pass, per run of the job.
    'batch_rows' => (int) env('MASK_BATCH_ROWS', 100),

    // How long one run starts new rows, and when the worker ends it. Keep the second below the worker's --timeout.
    'job_seconds' => (int) env('MASK_JOB_SECONDS', 40),
    'job_timeout' => (int) env('MASK_JOB_TIMEOUT', 55),

    // Retries on a busy or slow bridge, and on a job of the bridge that timed out, with a doubling wait.
    'retries' => (int) env('MASK_RETRIES', 3),
    'retry_base_ms' => (int) env('MASK_RETRY_BASE_MS', 250),
    'retry_max_ms' => (int) env('MASK_RETRY_MAX_MS', 4000),

    // How long an import waits when the bridge cannot be reached, before the next run tries again.
    'pause_seconds' => (int) env('MASK_PAUSE_SECONDS', 60),

    // What the models registry records for the model that found a span, beside the name the bridge
    // reports: by default the bridge release of the installed client; the worker image's digest when
    // the deployment passes it (the bridge reports no file hash of its own).
    'model_revision' => (string) env('MASK_MODEL_REVISION', 'php-python-ai-bridge '.(InstalledVersions::getPrettyVersion('cristiangirlea/php-python-ai-bridge') ?? 'unknown')),
    'model_file_hash' => (string) env('MASK_MODEL_FILE_HASH', ''),

];
