<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release-level acceptance for BUG-21: unknown CLI options must produce a clear
 * error and exit 1 on the distributed `.phar`, with no silent loss of other
 * options (notably `--config`).
 *
 * @group release
 */
class UnknownOptionReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs(['echo_job' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
    }

    /** @test */
    public function flow_rejects_unknown_long_option_with_exit_1(): void
    {
        passthru("$this->alfil flow qa --foo=bar --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString('--foo', $this->getActualOutput());
    }

    /** @test */
    public function flows_rejects_unknown_long_option_with_exit_1(): void
    {
        passthru("$this->alfil flows qa --foo=bar --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString('--foo', $this->getActualOutput());
    }

    /**
     * `--fast-branch-fallback` was an inert CLI flag on `flows` (declared but
     * never read; only the `fast-branch-fallback` config option works). It was
     * removed, so passing it must now be rejected like any unknown option. The
     * config option keeps working (covered by ExecutionModesReleaseTest).
     *
     * @test
     */
    public function flows_rejects_removed_fast_branch_fallback_cli_flag(): void
    {
        passthru("$this->alfil flows qa --fast-branch-fallback=fast --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString('--fast-branch-fallback', $this->getActualOutput());
    }

    /** @test */
    public function job_rejects_unknown_long_option_before_dashdash_with_exit_1(): void
    {
        passthru("$this->alfil job echo_job --foo=bar --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString('--foo', $this->getActualOutput());
    }

    /** @test */
    public function flow_rejects_dash_dash_separator_with_specific_message(): void
    {
        passthru("$this->alfil flow qa --config=$this->configPath -- extra 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('flow', $output);
        $this->assertStringContainsString('does not support', $output);
    }

    /** @test */
    public function flows_rejects_dash_dash_separator_with_specific_message(): void
    {
        passthru("$this->alfil flows qa --config=$this->configPath -- extra 2>&1", $exitCode);

        $this->assertEquals(1, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('flows', $output);
        $this->assertStringContainsString('does not support', $output);
    }

    /** @test */
    public function job_still_passes_args_after_dashdash_to_tool(): void
    {
        $this->configurationFileBuilder
            ->setV3Jobs(['echo_job' => ['type' => 'custom', 'script' => '/bin/echo base']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --dry-run --config=$this->configPath -- --tool-flag 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('--tool-flag', $this->getActualOutput());
    }

    /**
     * 4.1 — `--no-ansi` is a global option, the negation of `--ansi`, and the
     * three execution commands refused it as unknown.
     *
     * What is asserted is that the option is accepted and the command runs.
     * Whether escapes reach the output is another contract, and not one this
     * test can pin: on a CI runner (where the release suite runs) the binary
     * colours its job lines on purpose, with or without the option, and through
     * a pipe outside CI it does not colour either way.
     *
     * @test
     * @dataProvider executionCommands
     */
    public function no_ansi_is_accepted_by_the_execution_commands(string $command): void
    {
        $output = [];
        exec("$this->alfil $command --no-ansi --config=$this->configPath 2>&1", $output, $exitCode);
        $text = implode("\n", $output);

        $this->assertSame(0, $exitCode, $text);
        $this->assertStringNotContainsString('does not exist', $text);
        $this->assertStringContainsString('Results: 1/1 passed', $text);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function executionCommands(): array
    {
        return [
            'flow'  => ['flow qa'],
            'flows' => ['flows qa'],
            'job'   => ['job echo_job'],
        ];
    }

    /**
     * 4.1 — a flag given a value, or an argument too many, makes Symfony stop
     * binding the command line. The binary used to carry on with what had been
     * read: `--dry-run=1` at the end of the line ran the flow for real. The job
     * leaves a marker, so "refused" is told apart from "ran anyway".
     *
     * @test
     * @dataProvider linesThatDoNotBind
     */
    public function a_command_line_that_does_not_bind_is_refused_without_running(string $line, string $expectedError): void
    {
        $marker = self::TESTS_PATH . '/job-ran.marker';
        $this->configurationFileBuilder
            ->setV3Jobs(['echo_job' => ['type' => 'custom', 'script' => "touch $marker"]]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $output = [];
        exec("$this->alfil " . str_replace('{config}', "--config=$this->configPath", $line) . ' 2>&1', $output, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($expectedError, implode("\n", $output));
        $this->assertFileDoesNotExist($marker, 'no job may run on a command line that was not understood');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function linesThatDoNotBind(): array
    {
        return [
            'flow · flag with a value, last'   => ['flow qa {config} --dry-run=1', '"--dry-run" option does not accept a value.'],
            'flow · flag with a value, first'  => ['flow qa --fail-fast=1 {config}', '"--fail-fast" option does not accept a value.'],
            'flows · flag with a value, last'  => ['flows qa {config} --dry-run=1', '"--dry-run" option does not accept a value.'],
            'job · flag with a value, last'    => ['job echo_job {config} --dry-run=1', '"--dry-run" option does not accept a value.'],
            'flow · argument too many'         => ['flow qa {config} extra', 'Too many arguments'],
            'job · argument too many'          => ['job echo_job {config} extra', 'Too many arguments'],
        ];
    }
}
