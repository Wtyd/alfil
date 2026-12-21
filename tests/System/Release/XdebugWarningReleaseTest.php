<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — the phar says on stderr that Xdebug slows it down.
 *
 * @group release
 */
class XdebugWarningReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_warns_that_xdebug_slows_it_down(): void
    {
        if (!extension_loaded('xdebug')) {
            $this->markTestSkipped('This PHP has no Xdebug.');
        }
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['fine']]])
            ->setV3Jobs(['fine' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $stderr = (string) shell_exec(sprintf(
            'XDEBUG_MODE=debug %s flow qa --format=json --config=%s 2>&1 >/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $this->assertStringContainsString('Xdebug is on (mode: debug)', $stderr);
    }
}
