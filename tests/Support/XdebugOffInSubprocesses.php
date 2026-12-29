<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Runner\BeforeFirstTestHook;

/**
 * Turns Xdebug off in the Alfil processes the tests start: with it on, they
 * warn that it slows them down. CI has no Xdebug.
 *
 * An <env> in phpunit.xml would say the same, but phpunit reads it before the
 * coverage driver looks at that very variable, and the suite then runs without
 * measuring coverage.
 */
final class XdebugOffInSubprocesses implements BeforeFirstTestHook
{
    public function executeBeforeFirstTest(): void
    {
        putenv('XDEBUG_MODE=off');
        $_ENV['XDEBUG_MODE'] = 'off';
    }
}
