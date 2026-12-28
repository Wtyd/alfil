<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * @group release
 */
class SystemInfoReleaseTest extends ReleaseTestCase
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
    public function it_shows_system_info()
    {
        passthru("$this->alfil system:info", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('Available CPUs', $this->getActualOutput());
    }

    /**
     * Only a container with a limit and a warm page cache can tell.
     *
     * @test
     */
    public function phar_counts_the_page_cache_of_the_container_as_available()
    {
        $limit = $this->cgroupMb('memory.max', '');
        $cache = $this->cgroupMb('memory.stat', 'inactive_file ');
        if ($limit === null || $cache < 1024) {
            $this->markTestSkipped('It needs a container with a memory limit and 1 GB of page cache');
        }
        $used = $this->cgroupMb('memory.current', '');

        $payload = json_decode((string) shell_exec("$this->alfil system:info --format=json 2>/dev/null"), true);

        // Half of the cache leaves room for what changes from one reading to the other.
        $this->assertGreaterThan($limit - $used + $cache / 2, $payload['memory']['availableMb']);
    }

    private function cgroupMb(string $file, string $label): ?int
    {
        $path = "/sys/fs/cgroup/$file";
        $content = is_readable($path) ? (string) file_get_contents($path) : '';
        return preg_match("/^$label(\d+)$/m", $content, $bytes) === 1 ? intdiv((int) $bytes[1], 1024 * 1024) : null;
    }
}
