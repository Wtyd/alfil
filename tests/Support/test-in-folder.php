<?php

// TestInAFolder as the only test of a PHPUnit process whose folder is the one
// given: `php test-in-folder.php <folder, relative to the project> <method>`.
//
// Exit code 0 if the test passed and 2 if it did not. The guard of the folder
// (FileSystemTrait) ends the process with 1 before the test touches anything.

require __DIR__ . '/../../vendor/autoload.php';

define('ALFIL_TESTS_PATH', $argv[1]);

$result = (new \Tests\Doubles\TestInAFolder($argv[2], '', $argv[1]))->run();

exit($result->wasSuccessful() ? 0 : 2);
