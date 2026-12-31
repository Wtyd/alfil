<?php

// PHPUnit's bootstrap: the autoloader, and the folder the tests of this
// process work in. A constant, so the 83 test classes that build their paths
// from SystemTestCase::TESTS_PATH (data providers included) need not know.

require_once __DIR__ . '/../vendor/autoload.php';

define('ALFIL_TESTS_PATH', \Tests\Utils\TestsPath::forProcess($_SERVER['argv'] ?? [], getenv('TEST_TOKEN')));
