<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — conf:check warns when a job already starts with the executable
 * prefix its flow adds.
 *
 * @group release
 */
class RepeatedExecutablePrefixReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_warns_about_a_prefix_written_twice(): void
    {
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => [
                'options' => ['executable-prefix' => './php-executable'],
                'jobs'    => ['composer_validate'],
            ]
            ])
            ->setV3Jobs(['composer_validate' => ['type' => 'custom', 'script' => './php-executable composer.phar validate']]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            '%s conf:check --format=json --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $payload = json_decode($output, true);
        $this->assertIsArray($payload, $output);
        $this->assertTrue($payload['valid']);
        $this->assertStringContainsString(
            "Job 'composer_validate': its command already starts with './php-executable'",
            implode("\n", $payload['warnings'])
        );
    }
}
