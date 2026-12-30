<?php

return [
    'text_chars' => (int) env('SENTIMENT_TEXT_CHARS', 1020),
    'batch_texts' => (int) env('SENTIMENT_BATCH_TEXTS', 32),
    'task_timeout_ms' => (int) env('SENTIMENT_TASK_TIMEOUT_MS', env('EMBED_TASK_TIMEOUT_MS', env('MASK_TASK_TIMEOUT_MS', 20000))),
    'job_seconds' => (int) env('SENTIMENT_JOB_SECONDS', env('EMBED_JOB_SECONDS', env('MASK_JOB_SECONDS', 40))),
    'job_timeout' => (int) env('SENTIMENT_JOB_TIMEOUT', env('EMBED_JOB_TIMEOUT', env('MASK_JOB_TIMEOUT', 55))),
    'model_manifest_dir' => (string) env('SENTIMENT_MODEL_MANIFEST_DIR', env('MASK_MODEL_MANIFEST_DIR', '')),
];
