<?php

// A process that takes a folder (TestsPath::claim) and keeps it until told to
// let go: `php hold-folder.php <folder> <ready> <release> <done> [child]`.
//
// It creates <ready> once it has the folder, ends when <release> appears and
// creates <done> on its way out. With `child` it ends at once and leaves a
// process of its own waiting instead (the one that then creates <done>): what
// a test does when it does not reap what it started.
// Neither waits more than ten seconds, whatever happens to the test.

require __DIR__ . '/../../vendor/autoload.php';

[, $folder, $ready, $release, $done] = $argv;

if (!\Tests\Utils\TestsPath::claim($folder)) {
    exit(3);
}

if (($argv[5] ?? '') === 'child') {
    $wait = sprintf(
        'i=0; while [ ! -e %s ] && [ $i -lt 500 ]; do sleep 0.02; i=$((i+1)); done; touch %s',
        escapeshellarg($release),
        escapeshellarg($done)
    );
    exec("($wait) > /dev/null 2>&1 &");
    touch($ready);
    exit(0);
}

touch($ready);
for ($i = 0; $i < 500 && !file_exists($release); $i++) {
    usleep(20000);
    clearstatcache();
}
touch($done);
