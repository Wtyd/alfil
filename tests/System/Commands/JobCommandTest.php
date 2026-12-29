<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Symfony\Component\Process\Process;
use Tests\Doubles\FileUtilsFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtilsInterface;

class JobCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /** @test */
    public function it_runs_a_single_job_successfully()
    {
        $this->artisan("job phpcs_src --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('passed');
    }

    /** @test */
    public function it_shows_error_for_undefined_job()
    {
        $this->artisan("job nonexistent --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('is not defined');
    }

    /** @test */
    public function it_shows_available_jobs_when_undefined()
    {
        $this->artisan("job nonexistent --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('Available jobs');
    }

    /**
     * One line and nothing else: in 3.8.1 the exception escaped with its trace.
     * What the file returns instead of an array is in FlowsCommandTest.
     *
     * @test
     */
    public function it_rejects_a_configuration_that_does_not_return_an_array()
    {
        $this->configurationFileBuilder->setBody('return true;')->buildInFileSystem();

        $this->artisan("job phpcs_src --config=$this->configPath")
            ->assertExitCode(1)
            ->matchesRegularExpression('/\APHP configuration file does not return an array\.\R\z/');
    }

    /** @test */
    public function it_rejects_a_v2_configuration()
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addRootKey('Options', ['execution' => 'full'])
            ->addRootKey('Tools', ['phpstan'])
            ->buildInFileSystem();

        $this->artisan("job phpcs_src --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('v2 configuration format (Options/Tools) is not supported since 4.0');
    }

    /** @test */
    public function it_supports_json_output_format()
    {
        $this->artisan("job phpcs_src --format=json --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('"flow"')
            ->containsStringInOutput('"success"')
            ->containsStringInOutput('"jobs"');
    }

    /** @test */
    public function it_supports_junit_output_format()
    {
        $this->artisan("job phpcs_src --format=junit --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('<?xml')
            ->containsStringInOutput('testsuite');
    }

    /** @test */
    public function returns_exit_1_when_config_has_validation_errors()
    {
        $witness = self::TESTS_PATH . '/ran';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'executable-prefix' => 123,
            ])
            ->setV3Flows(['qa' => ['jobs' => ['job1']]])
            ->setV3Jobs(['job1' => ['type' => 'custom', 'script' => "touch $witness"]])
            ->buildInFileSystem();

        $this->artisan("job job1 --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("'executable-prefix' must be a string.");

        $this->assertFileDoesNotExist($witness);
    }

    /** @test */
    public function applies_fast_branch_mode_to_accelerable_job()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'lint_job' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                    'accelerable' => true,
                ],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['lint_job']]])
            ->buildInFileSystem();

        // Bind a configured fake instance so it reaches the lazily resolved JobRunner.
        $fileUtils = new FileUtilsFake();
        $fileUtils->setDetectedMainBranch('main');
        $fileUtils->setBranchDiffFiles(['src/InTheBranch.php', 'tests/FooTest.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/InTheBranch.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $this->artisan("job lint_job --fast-branch --dry-run --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('/bin/echo src/InTheBranch.php')
            ->notContainsStringInOutput('tests/FooTest.php');
    }

    /** @test */
    public function parses_cli_extra_arguments_after_double_dash()
    {
        $originalArgv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = ['githooks', 'job', 'phpcs_src', '--', 'extra-one', 'extra-two'];

        try {
            $this->artisan("job phpcs_src --dry-run --config=$this->configPath")
                ->assertExitCode(0)
                ->containsStringInOutput('true extra-one extra-two');
        } finally {
            $_SERVER['argv'] = $originalArgv;
        }
    }

    /** @test */
    public function it_applies_fast_mode_to_accelerable_job()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'lint_job' => ['type' => 'custom', 'executable-path' => '/bin/echo', 'paths' => ['src'], 'accelerable' => true],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['lint_job']]])
            ->buildInFileSystem();

        // Bind a configured fake instance so it reaches the lazily resolved JobRunner.
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Modified.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Modified.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $this->artisan("job lint_job --fast --dry-run --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('src/Modified.php');
    }

    /** @test */
    public function it_writes_a_report_file_via_cli_flag()
    {
        $sarifPath = getcwd() . '/' . self::TESTS_PATH . '/job-multireport.sarif';
        @unlink($sarifPath);

        try {
            $this->artisan("job phpcs_src --report-sarif=$sarifPath --config=$this->configPath")
                ->assertExitCode(0);

            $this->assertFileExists($sarifPath);
            $sarif = json_decode(strval(file_get_contents($sarifPath)), true);
            $this->assertSame('2.1.0', $sarif['version'] ?? null);
        } finally {
            @unlink($sarifPath);
        }
    }

    /**
     * `job` and `flow` take the same steps, each in its own runner: whatever only
     * one of them does shows up here. The reports are the ones declared for every
     * flow, which a job writes too.
     *
     * @test
     */
    public function it_says_the_same_as_a_flow_with_only_that_job(): void
    {
        $dir = getcwd() . '/' . self::TESTS_PATH;
        $printed = getcwd() . '/tests/fixtures/tool-outputs/phpmd/F_json_errors.stdout';
        file_put_contents("$dir/phpmd", "#!/bin/sh\ncat '$printed'\nexit 2\n");
        chmod("$dir/phpmd", 0755);
        $reports = ['json' => "$dir/qa.json", 'junit' => "$dir/qa.xml", 'codeclimate' => "$dir/cc.json", 'sarif' => "$dir/qa.sarif"];
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => 2, 'time-budget' => ['warn-after' => 60, 'fail-after' => 90], 'reports' => $reports])
            ->setV3Flows(['qa' => ['jobs' => ['tool']]])
            ->setV3Jobs([
                'tool' => [
                    'type'            => 'phpmd',
                    'executable-path' => "$dir/phpmd",
                    'paths'           => ['src'],
                    'warn-after'      => 60,
                    'memory'          => ['fail-above' => 4000],
                    'pahts'           => ['a key that no job has, for a warning'],
                ],
            ])
            ->buildInFileSystem();
        // The times, and the memory: a job this short may be over before it is measured.
        $volatile = '/\b[\d.]+m?s\b|(?<= time=")[\d.]+|"(?:startedAt|endedAt|duration|totalJobDuration|availableMb|avg\d+|memoryPeak)": .+/';

        $said = [];
        foreach (['flow qa', 'job tool'] as $command) {
            $process = new Process(
                array_merge([PHP_BINARY, getcwd() . '/alfil'], explode(' ', $command), ["--config=$this->configPath"]),
                null,
                ['GITHUB_ACTIONS' => false, 'GITLAB_CI' => false]
            );
            $process->run();
            $said[$command] = preg_replace($volatile, '…', array_map('file_get_contents', $reports) + [
                'stdout' => $process->getOutput(),
                'stderr' => $process->getErrorOutput(),
                'exit'   => (string) $process->getExitCode(),
            ]);
            array_map('unlink', $reports);
        }

        // Each run is named after what was run.
        $flow = str_replace(['"flow": "qa"', '<testsuite name="qa"'], ['"flow": "tool"', '<testsuite name="tool"'], $said['flow qa']);
        $this->assertSame($flow, $said['job tool']);
        $this->assertStringContainsString('UndefinedVariable', $said['job tool']['sarif']);
    }

    /**
     * BUG-21 · casilla #9 — flag desconocido `--foo=bar` antes del `--`
     * coexistiendo con `--config=X`. Antes del fix, `--foo` se silenciaba y
     * `--config` se perdía. Post-fix, el concern detecta `--foo` y aborta con
     * exit 1, sin ejecutar el job.
     *
     * @test
     */
    public function unknown_long_option_before_dashdash_returns_exit_1_without_losing_config(): void
    {
        $this->artisan("job phpcs_src --foo=bar --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('--foo')
            ->notContainsStringInOutput('passed');
    }

    /**
     * BUG-21 · casilla #10 — flag desconocido antes del `--`, args válidos
     * después. El error sobre `--foo` debe primar; el tool no debe ejecutarse.
     *
     * @test
     */
    public function unknown_option_before_dashdash_still_errors_when_passthrough_exists(): void
    {
        $this->artisan("job phpcs_src --foo=bar --config=$this->configPath -- --filter=X")
            ->assertExitCode(1)
            ->containsStringInOutput('--foo');
    }

    /**
     * BUG-21 · casilla #13 — shortcut desconocido (`-x`).
     *
     * @test
     */
    public function unknown_short_option_returns_exit_1(): void
    {
        $this->artisan("job phpcs_src -x --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('passed');
    }

    /**
     * BUG-21 · casilla #12 — flag con pinta de githooks (`--config=Y`) **después**
     * del `--` se pasa al tool tal cual, sin que githooks lo procese ni cause
     * error. No-regresión del passthrough.
     *
     * @test
     */
    public function known_looking_option_after_dashdash_is_passthrough_not_validated(): void
    {
        $argument = '--config=/tmp/looks-like-githooks-but-goes-to-tool.php';
        $originalArgv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = ['githooks', 'job', 'phpcs_src', '--', $argument];

        try {
            $this->artisan("job phpcs_src --dry-run --config=$this->configPath -- $argument")
                ->assertExitCode(0)
                ->containsStringInOutput("true $argument");
        } finally {
            $_SERVER['argv'] = $originalArgv;
        }
    }
}
