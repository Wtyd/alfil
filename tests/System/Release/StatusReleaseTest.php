<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * @group release
 */
class StatusReleaseTest extends ReleaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configurationFileBuilder->enableV3Mode();

        file_put_contents(
            self::TESTS_PATH . '/githooks.php',
            $this->configurationFileBuilder->buildV3Php()
        );
    }

    /** @test */
    public function it_shows_status_information()
    {
        passthru("$this->alfil status", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('Alfil Status', $this->getActualOutput());
    }

    /**
     * @test
     *
     * What git cannot run is not an installed hook, whatever its name: a
     * directory called like a configured event leaves the event `missing`,
     * while the script that is really there — the repository's own
     * pre-commit, which this configuration does not declare — is still an
     * orphan. In `.alfil/hooks/`, where this repository keeps its hooks; the
     * `.githooks/` of before 4.1 is covered by AlfilDirectoryReleaseTest.
     */
    public function a_directory_named_after_a_configured_event_leaves_it_missing()
    {
        if (file_exists('.alfil/hooks/pre-push')) {
            $this->markTestSkipped('This repository already has something at .alfil/hooks/pre-push.');
        }
        $this->configurationFileBuilder->setV3Hooks(['pre-push' => ['qa']]);
        file_put_contents(self::TESTS_PATH . '/githooks.php', $this->configurationFileBuilder->buildV3Php());
        mkdir('.alfil/hooks/pre-push', 0755, true);

        try {
            passthru("$this->alfil status --format=json --config=" . self::TESTS_PATH . '/githooks.php 2>/dev/null', $exitCode);
        } finally {
            rmdir('.alfil/hooks/pre-push');
        }

        $this->assertSame(0, $exitCode);
        $payload = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($payload, 'status --format=json must print a JSON document');
        $this->assertSame(
            ['pre-push' => ['missing', false], 'pre-commit' => ['orphan', true]],
            array_map(
                static fn(array $event): array => [$event['status'], $event['executable']],
                array_column($payload['events'], null, 'event')
            )
        );
    }
}
