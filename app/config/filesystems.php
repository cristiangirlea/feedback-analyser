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

        // Uploaded files, kept only while their import is unfinished. Outside the web root, never served.
        'uploads' => [
            'driver' => 'local',
            'root' => env('UPLOAD_ROOT', storage_path('app/uploads')),
            'serve' => false,
            'throw' => true,
            'visibility' => 'private',
        ],

    ],

];
