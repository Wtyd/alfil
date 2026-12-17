<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — in the fast modes a job only receives the files its tool reads:
 * a README.md under src/ no longer reaches phpstan.
 *
 * @group release
 */
class FileExtensionsReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_does_not_hand_phpstan_a_file_it_does_not_read(): void
    {
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs(['phpstan_src' => ['type' => 'phpstan', 'paths' => [self::TESTS_PATH . '/src']]]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());
        file_put_contents(self::TESTS_PATH . '/src/User.php', '<?php');
        file_put_contents(self::TESTS_PATH . '/src/README.md', '# Notes');

        $output = (string) shell_exec(sprintf(
            '%s flow qa --files=%s --dry-run --format=json --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg(self::TESTS_PATH . '/src/User.php,' . self::TESTS_PATH . '/src/README.md'),
            escapeshellarg($config)
        ));

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, $output);
        $command = $decoded['jobs'][0]['command'];
        $this->assertStringContainsString('src/User.php', $command);
        $this->assertStringNotContainsString('README.md', $command);
    }
}
