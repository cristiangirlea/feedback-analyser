<?php

// The analyst service: its address, its token and how long one HTTP call to it may take. The
// stages that send it work have their own settings (config/themes.php).
return [

    'url' => (string) env('ANALYST_URL', ''),

    'token' => (string) env('ANALYST_TOKEN', ''),

    'request_timeout_ms' => (int) env('ANALYST_REQUEST_TIMEOUT_MS', 2000),

];
