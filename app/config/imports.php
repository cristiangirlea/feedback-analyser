<?php

// The limits of an upload and of the job that reads it. Sizes are bytes unless the name says otherwise.
return [

    // The private disk an upload waits on while its import is unfinished.
    'disk' => 'uploads',

    // The key the dedup keys are made with; without one, or with a short one, nothing can be uploaded.
    'dedup_key' => (string) env('IMPORT_DEDUP_KEY', ''),

    // The web server in front and PHP's own upload limits must allow at least this much.
    'max_file_bytes' => (int) env('IMPORT_MAX_FILE_BYTES', 20 * 1024 * 1024),

    // A file with more rows than this fails as a whole.
    'max_rows' => (int) env('IMPORT_MAX_ROWS', 100000),

    // One line, one CSV record with its embedded newlines, or one JSON object; a longer one is a bad row.
    'max_line_bytes' => (int) env('IMPORT_MAX_LINE_BYTES', 1024 * 1024),

    'max_text_chars' => (int) env('IMPORT_MAX_TEXT_CHARS', 20000),

    // Columns of a CSV record, or keys of a JSON object counted at every level.
    'max_keys' => (int) env('IMPORT_MAX_KEYS', 200),

    'json_max_depth' => (int) env('IMPORT_JSON_MAX_DEPTH', 8),

    // Rows written in one transaction.
    'batch_rows' => (int) env('IMPORT_BATCH_ROWS', 500),

    // An import whose share of bad rows is above this fails.
    'failure_share' => (float) env('IMPORT_FAILURE_SHARE', 0.5),

    // How long one run of the job works before it hands over to the next run, and when the worker ends it.
    'job_seconds' => (int) env('IMPORT_JOB_SECONDS', 40),
    'job_timeout' => (int) env('IMPORT_JOB_TIMEOUT', 55),

    // Rows the preview describes.
    'preview_rows' => (int) env('IMPORT_PREVIEW_ROWS', 20),

    // PHP's folder for uploads in progress (its upload_tmp_dir), swept of what a dead process left; empty, not swept.
    'incoming_dir' => (string) env('PHP_UPLOAD_TMP_DIR', ''),

    // How long the upload of a failed import, or one that was never started, is kept.
    'failed_upload_hours' => (int) env('IMPORT_FAILED_UPLOAD_HOURS', 24),

];
