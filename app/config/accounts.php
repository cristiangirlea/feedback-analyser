<?php

return [

    // Off: people join by invitation, and only the installation's first account registers freely.
    // On: anyone may register an account with a workspace, and the address is not verified.
    'registration_open' => filter_var(env('REGISTRATION_OPEN', false), FILTER_VALIDATE_BOOL),

];
