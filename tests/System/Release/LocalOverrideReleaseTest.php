<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * Release tests for `githooks.local.php` per-developer override introduced
 * in 3.1. Merges over the main config with `array_replace_recursive`.
 *
 * @group release
 */
class LocalOverrideReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $configPath;

    private string $localConfigPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->localConfigPath = self::TESTS_PATH . '/githooks.local.php';

        $this->configurationFileBuilder->enableV3Mode();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        @unlink($this->localConfigPath);
        parent::tearDown();
    }

    /** @test */
    public function local_override_merges_executable_prefix(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['my_job']]])
            ->setV3Jobs([
                'my_job' => [
                    'type' => 'custom',
                    'executable-path' => 'original-tool',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        file_put_contents($this->localConfigPath, $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(["executable-prefix" => "/bin/echo DOCKER"])
            ->buildPhp());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('DOCKER original-tool', $this->getActualOutput());
    }

    /** @test */
    public function local_override_replaces_job_property(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['my_job']]])
            ->setV3Jobs([
                'my_job' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                    'other-arguments' => '--original',
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        file_put_contents($this->localConfigPath, $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Jobs(["my_job" => ["other-arguments" => "--overridden"]])
            ->buildPhp());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('--overridden', $output);
        $this->assertStringNotContainsString('--original', $output);
    }

    /**
     * @test
     * @dataProvider overridesOfTheJob
     *
     * The hook is installed before the override exists, as in the clone of a
     * developer who writes one later.
     *
     * @param array<string, mixed> $override
     * @param array{int, string[], bool} $outcome exit code, what has run, and whether the mistake is named
     */
    public function every_way_of_running_a_job_obeys_the_override(array $override, array $outcome): void
    {
        $binary = (string) realpath($this->alfil);
        $this->setUpGitSandbox();
        symlink($binary, 'alfil');
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => './alfil', 'pre-commit' => ['qa']])
            ->addV3Flow('qa', ['my_job'])
            ->addV3Job('my_job', 'custom', ['script' => 'touch main.ran']);
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());
        exec('./alfil hook 2>&1');
        $this->configurationFileBuilder->withoutDefaults()->setV3Jobs(['my_job' => $override]);
        file_put_contents('alfil.local.php', $this->configurationFileBuilder->buildV3Php());

        $commands = [
            './alfil flow qa',
            './alfil flows qa',
            './alfil job my_job',
            './alfil hook:run pre-commit',
            'git commit --allow-empty -m "a real commit"',
        ];
        $observed = [];
        foreach ($commands as $command) {
            $output = [];
            exec("$command 2>&1", $output, $exitCode);
            $ran = glob('*.ran');
            array_map('unlink', $ran);
            $observed[$command] = [$exitCode, $ran, strpos(implode("\n", $output), "key 'failFast' was removed") !== false];
        }

        $this->assertSame(array_fill_keys($commands, $outcome), $observed);
    }

    /** @return array<string, array{array<string, mixed>, array{int, string[], bool}}> */
    public function overridesOfTheJob(): array
    {
        return [
            'another script' => [['script' => 'touch override.ran'], [0, ['override.ran'], false]],
            'a mistake'      => [['failFast' => true], [1, [], true]],
        ];
    }

    /** @test */
    public function without_local_override_works_normally(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['my_job']]])
            ->setV3Jobs([
                'my_job' => ['type' => 'custom', 'script' => '/bin/echo no-override'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('/bin/echo no-override', $this->getActualOutput());
    }

    /** @test */
    public function local_override_and_prefix_work_together(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['my_job']]])
            ->setV3Jobs([
                'my_job' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        file_put_contents($this->localConfigPath, $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(["executable-prefix" => "/bin/echo DOCKER"])
            ->buildPhp());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();

        $this->assertStringContainsString('DOCKER', $output);
        $this->assertStringContainsString('/bin/echo', $output);
        $this->assertStringContainsString('src', $output);
    }
}
