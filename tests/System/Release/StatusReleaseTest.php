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
     * `.githooks/history/` holds the run history Alfil itself writes. It was
     * reported as one more hook: orphan, and executable. The binary runs
     * against the repository's own `.githooks/`, so the directory is created
     * there and removed again only when this test made it.
     */
    public function it_does_not_report_the_run_history_directory_as_a_hook()
    {
        $created = !is_dir('.githooks/history') && mkdir('.githooks/history', 0755, true);

        try {
            passthru("$this->alfil status --format=json 2>/dev/null", $exitCode);
        } finally {
            if ($created) {
                @rmdir('.githooks/history');
            }
        }

        $this->assertSame(0, $exitCode);
        $payload = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($payload, 'status --format=json must print a JSON document');
        $this->assertNotEmpty($payload['events']);
        $this->assertNotContains('history', array_column($payload['events'], 'event'));
    }

    /** @test The table of the text report has no row for it either. */
    public function the_text_report_has_no_row_for_the_run_history_directory()
    {
        $created = !is_dir('.githooks/history') && mkdir('.githooks/history', 0755, true);

        try {
            passthru("$this->alfil status 2>&1", $exitCode);
        } finally {
            if ($created) {
                @rmdir('.githooks/history');
            }
        }

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('| pre-commit', $this->getActualOutput());
        $this->assertStringNotContainsString('history', $this->getActualOutput());
    }

    /**
     * @test
     *
     * What git cannot run is not an installed hook, whatever its name: a
     * directory called like a configured event leaves the event `missing`,
     * while the script that is really there — the repository's own
     * pre-commit, which this configuration does not declare — is still an
     * orphan.
     */
    public function a_directory_named_after_a_configured_event_leaves_it_missing()
    {
        if (file_exists('.githooks/pre-push')) {
            $this->markTestSkipped('This repository already has something at .githooks/pre-push.');
        }
        $this->configurationFileBuilder->setV3Hooks(['pre-push' => ['qa']]);
        file_put_contents(self::TESTS_PATH . '/githooks.php', $this->configurationFileBuilder->buildV3Php());
        mkdir('.githooks/pre-push', 0755, true);

        try {
            passthru("$this->alfil status --format=json --config=" . self::TESTS_PATH . '/githooks.php 2>/dev/null', $exitCode);
        } finally {
            rmdir('.githooks/pre-push');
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
