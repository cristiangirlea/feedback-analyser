<?php

// The embedding stage: what it sends the bridge and how long it works. The bridge's address, token and
// request timeout are its own provider's settings; the waits between retries and the pause after a
// failing bridge are the masking stage's (MASK_RETRIES, MASK_RETRY_BASE_MS, MASK_RETRY_MAX_MS,
// MASK_PAUSE_SECONDS), since both stages talk to the same bridge.
return [

    // The longest window of a long comment, in characters (code points); a comment no longer is one window.
    'window_chars' => (int) env('EMBED_WINDOW_CHARS', 512),

    // Texts to one bridge job; the bridge takes at most 32.
    'batch_texts' => (int) env('EMBED_BATCH_TEXTS', 32),

    // The bridge's deadline for one job, queue time included.
    'task_timeout_ms' => (int) env('EMBED_TASK_TIMEOUT_MS', 20000),

    // How long one run starts new batches, and when the worker ends it; the masking job's unless set, since one worker runs both.
    'job_seconds' => (int) env('EMBED_JOB_SECONDS', env('MASK_JOB_SECONDS', 40)),
    'job_timeout' => (int) env('EMBED_JOB_TIMEOUT', env('MASK_JOB_TIMEOUT', 55)),

    // The folder of the bridge's model files, whose embed/manifest.json names the files of the embedding model.
    'model_manifest_dir' => (string) env('EMBED_MODEL_MANIFEST_DIR', (string) env('MASK_MODEL_MANIFEST_DIR', '')),

];
