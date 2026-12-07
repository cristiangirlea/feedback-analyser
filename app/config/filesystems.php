<?php

return [

    'default' => 'local',

    'disks' => [

        // Private files only; nothing is served from disk.
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'serve' => false,
            'throw' => true,
        ],

    ],

];
