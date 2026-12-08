<?php

// `links => skip`: the local adapter refuses symlinks by default and throws as
// soon as a listing meets one. Matching a file against a job's `paths` lists
// that directory, so a single symlink anywhere under a path (a shared folder,
// a published assets directory) broke every run that filters files.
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
