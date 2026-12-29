<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

class HookRunCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /** @test */
    public function it_runs_flows_for_configured_event()
    {
        $log = getcwd() . '/' . self::TESTS_PATH . '/ran.log';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['lint'], 'pre-push' => ['qa']])
            ->setV3Jobs([
                'lint' => ['type' => 'custom', 'script' => "echo lint >> $log"],
                'phpcs_src' => ['type' => 'custom', 'script' => "echo phpcs >> $log"],
                'phpstan_src' => ['type' => 'custom', 'script' => "echo phpstan >> $log"],
            ])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-push --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame("phpcs\nphpstan\n", file_get_contents($log));
    }

    /** @test */
    public function it_shows_message_when_event_not_configured()
    {
        $this->artisan("hook:run post-merge --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('No flows or jobs configured');
    }

    /** @test */
    public function it_rejects_a_v2_configuration()
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addRootKey('Options', ['execution' => 'full'])
            ->addRootKey('Tools', ['phpstan'])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-commit --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('v2 configuration format (Options/Tools) is not supported since 4.0');
    }

    /** @test */
    public function it_shows_message_when_no_hooks_section()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-commit --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("No 'hooks' section found");
    }

    /** @test The refs after it run too, and that they pass does not hide it. */
    public function it_returns_exit_1_when_a_job_fails()
    {
        $log = getcwd() . '/' . self::TESTS_PATH . '/ran.log';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([
                'pre-push' => [
                    ['flow' => 'elsewhere', 'only-on' => ['nonexistent-branch']],
                    'style',
                    'lint',
                    'tests',
                ],
            ])
            ->setV3Flows([
                'elsewhere' => ['jobs' => ['deploy']],
                'style'     => ['jobs' => ['phpcs']],
                'tests'     => ['jobs' => ['phpunit']],
            ])
            ->setV3Jobs([
                'deploy'  => ['type' => 'custom', 'script' => "echo deploy >> $log"],
                'phpcs'   => ['type' => 'custom', 'script' => "echo phpcs >> $log"],
                'lint'    => ['type' => 'custom', 'script' => "echo lint >> $log && exit 1"],
                'phpunit' => ['type' => 'custom', 'script' => "echo phpunit >> $log"],
            ])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-push --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame("phpcs\nlint\nphpunit\n", file_get_contents($log));
    }

    /** @test */
    public function returns_exit_1_when_config_has_validation_errors()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'executable-prefix' => 123,
            ])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-commit --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("'executable-prefix' must be a string.")
            ->notContainsStringInOutput('phpcs_src');
    }

    /** @test A .yml is rejected on its extension, before anything is read. */
    public function it_rejects_a_yaml_configuration()
    {
        $yamlPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.yml';
        file_put_contents($yamlPath, "Tools:\n  - phpstan\n  invalid: [not closed\n");

        $this->artisan("hook:run pre-commit --config=$yamlPath")
            ->assertExitCode(1)
            ->containsStringInOutput('YAML configuration files are not supported since 4.0');
    }

    /** @test */
    public function exits_0_when_all_hook_refs_are_skipped_by_execution_conditions()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([
                'pre-commit' => [
                    ['flow' => 'qa', 'only-on' => ['nonexistent-branch']],
                ],
            ])
            ->buildInFileSystem();

        $this->artisan("hook:run pre-commit --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("All hook refs for event 'pre-commit' were skipped by execution conditions");
    }
}
