<?php

return [

    // How long a token from sign-in or register lives, in minutes.
    'sign_in_ttl_minutes' => (int) env('TOKEN_SIGN_IN_TTL_MINUTES', 43200),

    // How long an invitation can be accepted, in minutes (7 days).
    'invitation_ttl_minutes' => (int) env('INVITATION_TTL_MINUTES', 10080),

    // A token's last use is written at most this often, to spare a write per request.
    'last_used_resolution_seconds' => 60,

];
