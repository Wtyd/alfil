<?php

// `links => skip`: the local adapter refuses symlinks by default and throws as
// soon as a listing meets one. A directory listed through these disks may hold
// links nobody thought of, and one of them must not break the command.
return [
    'default' => 'local',
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => getcwd(),
            'links' => 'skip',
        ],
        'testing' => [
            'driver' => 'local',
            'root' => getcwd() . '/testsDir',
            'links' => 'skip',
        ],
    ],
];
