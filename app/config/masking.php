<?php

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

    // Texts sent to the bridge in one job, from one row or several in row order: 1 to 32, the client's limit.
    'texts_per_job' => (int) env('MASK_TEXTS_PER_JOB', 32),

    // Pending rows read from the upload in one pass, per run of the job.
    'batch_rows' => (int) env('MASK_BATCH_ROWS', 100),

    // How long one run starts new rows, and when the worker ends it. The app refuses to boot unless the first
    // fits one bridge request (BRIDGE_REQUEST_TIMEOUT_MS) and the second is below QUEUE_RETRY_AFTER.
    'job_seconds' => (int) env('MASK_JOB_SECONDS', 40),
    'job_timeout' => (int) env('MASK_JOB_TIMEOUT', 55),

    // Retries of one job on a busy, unreachable or slow bridge, with a doubling wait, before the import pauses; and
    // how many of a row's jobs may end without an answer (a crash, a timeout) before it is quarantined.
    'retries' => (int) env('MASK_RETRIES', 3),
    'retry_base_ms' => (int) env('MASK_RETRY_BASE_MS', 250),
    'retry_max_ms' => (int) env('MASK_RETRY_MAX_MS', 4000),

    // How long an import waits when the bridge cannot be reached, before the next run tries again.
    'pause_seconds' => (int) env('MASK_PAUSE_SECONDS', 60),

    // The folder where the bridge's model fetch left a manifest.json per model, with the revision and the SHA-256
    // of each file it checked; the registry records them. Without it masking pauses.
    'model_manifest_dir' => (string) env('MASK_MODEL_MANIFEST_DIR', ''),

];
