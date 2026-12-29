<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Doubles\HookStatusInspectorFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Hooks\HookStatusInspector;

class StatusCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /** @test */
    public function it_shows_status_with_hooks_configured()
    {
        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('Alfil Status')
            ->containsStringInOutput('pre-commit');
    }

    /** @test */
    public function it_shows_hooks_path_not_configured()
    {
        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('not configured');
    }

    /** @test */
    public function it_rejects_a_v2_configuration()
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addRootKey('Options', ['execution' => 'full'])
            ->addRootKey('Tools', ['phpstan'])
            ->buildInFileSystem();

        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('v2 configuration format (Options/Tools) is not supported since 4.0');
    }

    /** @test */
    public function it_shows_no_hooks_when_none_configured()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->buildInFileSystem();

        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('No hooks configured');
    }

    /** @test */
    public function renders_green_when_core_hooks_path_is_configured_to_githooks()
    {
        /** @var HookStatusInspectorFake $inspector */
        $inspector = $this->app->make(HookStatusInspector::class);
        $inspector->setHooksPathValue('.githooks');
        mkdir($this->path . '/.githooks', 0777, true);
        file_put_contents($this->path . '/.githooks/pre-commit', '#!/bin/sh');

        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('hooks path: .githooks (configured via core.hooksPath)')
            ->containsStringInOutput('| pre-commit | synced | qa      |');
    }

    /** @test */
    public function renders_yellow_warning_when_core_hooks_path_points_to_custom_location()
    {
        /** @var HookStatusInspectorFake $inspector */
        $inspector = $this->app->make(HookStatusInspector::class);
        $inspector->setHooksPathValue('custom/hooks/path');

        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("hooks path: custom/hooks/path (not .alfil/hooks — run 'alfil hook' to fix)");
    }

    /** @test */
    public function renders_missing_status_when_hook_is_configured_but_not_installed()
    {
        // The whole row: the legend names the three statuses whatever the table says.
        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('| pre-commit | missing | qa      |');
    }

    /** @test */
    public function renders_orphan_status_for_installed_hook_not_in_configuration()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->buildInFileSystem();

        mkdir($this->path . '/.githooks', 0777, true);
        file_put_contents($this->path . '/.githooks/post-checkout', '#!/bin/sh');

        $this->artisan("status --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('| post-checkout | orphan | (not in configuration) |');
    }

    /** @test A .yml is rejected on its extension, before anything is read. */
    public function it_rejects_a_yaml_configuration()
    {
        $yamlPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.yml';
        file_put_contents($yamlPath, "Tools:\n  - phpstan\n  invalid: [not closed\n");

        $this->artisan("status --config=$yamlPath")
            ->assertExitCode(1)
            ->containsStringInOutput('YAML configuration files are not supported since 4.0');
    }
}
