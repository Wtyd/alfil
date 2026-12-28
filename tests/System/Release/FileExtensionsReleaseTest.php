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

    /**
     * @test
     * BUG-52 — PHPCS 4 analyzes a file without extension named on its command
     * line (a hook script gave a warning and exit 2), so phpcs and phpcbf no
     * longer receive one. A file with an extension still reaches them.
     */
    public function phar_does_not_hand_phpcs_or_phpcbf_a_file_without_extension(): void
    {
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_src', 'phpcbf_src']]])
            ->setV3Jobs([
                'phpcs_src'  => ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => [self::TESTS_PATH . '/src']],
                'phpcbf_src' => ['type' => 'phpcbf', 'standard' => 'PSR12', 'paths' => [self::TESTS_PATH . '/src']],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());
        file_put_contents(self::TESTS_PATH . '/src/User.php', '<?php');
        file_put_contents(self::TESTS_PATH . '/src/pre-commit', "#!/bin/sh\n");
        file_put_contents(self::TESTS_PATH . '/src/.gitignore', "vendor\n");

        $output = (string) shell_exec(sprintf(
            '%s flow qa --files=%s --dry-run --format=json --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg(implode(',', [
                self::TESTS_PATH . '/src/User.php',
                self::TESTS_PATH . '/src/pre-commit',
                self::TESTS_PATH . '/src/.gitignore',
            ])),
            escapeshellarg($config)
        ));

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, $output);
        $this->assertCount(2, $decoded['jobs'], $output);
        foreach ($decoded['jobs'] as $job) {
            $this->assertStringContainsString('src/User.php', $job['command'], $job['name']);
            $this->assertStringNotContainsString('pre-commit', $job['command'], $job['name']);
            $this->assertStringNotContainsString('.gitignore', $job['command'], $job['name']);
        }
    }

    /**
     * @test
     * Without a UTF-8 locale PHP 7.4 reads the name of `日本.php` as `.php`,
     * and phpcs was skipped as if the only file were a dotfile.
     */
    public function phar_hands_phpcs_a_file_whose_name_starts_outside_ascii(): void
    {
        $config = self::TESTS_PATH . '/alfil.php';
        $file = self::TESTS_PATH . '/src/日本.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_src']]])
            ->setV3Jobs(['phpcs_src' => ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => [self::TESTS_PATH . '/src']]]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());
        file_put_contents($file, '<?php');

        $output = (string) shell_exec(
            "LC_ALL=C '" . PHP_BINARY . "' $this->alfil flow qa --files='$file' --dry-run --format=json --config='$config' 2>/dev/null"
        );

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, $output);
        $this->assertStringContainsString($file, (string) ($decoded['jobs'][0]['command'] ?? ''), $output);
    }
}
