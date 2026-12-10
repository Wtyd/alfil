<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release tests for the `--` separator that forwards extra arguments to the
 * underlying tool of a single `job` invocation (introduced in 3.1, extended
 * in 3.2 with structured-format support). The `flow` command intentionally
 * does NOT propagate `--` args to its constituent jobs.
 *
 * @group release
 */
class ExtraArgsReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    /** @test */
    public function job_passes_extra_args_after_double_dash_to_tool(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs([
                'echo_job' => ['type' => 'custom', 'script' => '/bin/echo base'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --dry-run --config=$this->configPath -- --extra-flag 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('--extra-flag', $this->getActualOutput());
    }

    /** @test */
    public function job_dry_run_shows_extra_args_in_command(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs([
                'echo_job' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --dry-run --config=$this->configPath -- --verbose --strict 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('--verbose', $output);
        $this->assertStringContainsString('--strict', $output);
    }

    /** @test */
    public function job_without_double_dash_works_normally(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs([
                'echo_job' => ['type' => 'custom', 'script' => '/bin/echo hello'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('/bin/echo hello', $output);
        $this->assertStringNotContainsString('--extra', $output);
    }

    /** @test */
    public function job_extra_args_appear_in_json_format(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs([
                'echo_job' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --dry-run --format=json --config=$this->configPath -- --extra-flag 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $json = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($json);
        $this->assertStringContainsString('--extra-flag', $json['jobs'][0]['command'] ?? '');
    }

    /** @test */
    public function job_real_execution_passes_extra_args_to_tool(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['echo_job']]])
            ->setV3Jobs([
                'echo_job' => ['type' => 'custom', 'script' => '/bin/echo base'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job echo_job --format=json --config=$this->configPath -- --appended 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $json = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($json);
        $this->assertStringContainsString('base --appended', $json['jobs'][0]['output'] ?? '');
    }

    /**
     * 3.2 added the `--` separator to all job dry-runs with JSON output —
     * the structured payload's `command` must reflect the appended args
     * verbatim regardless of order or quoting.
     *
     * @test
     */
    public function separator_dash_dash_appends_extra_args_to_tool_command(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['job_with_args']]])
            ->setV3Jobs([
                'job_with_args' => [
                    'type'           => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths'          => ['src'],
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(
            "$this->alfil job job_with_args --dry-run --format=json --config=$this->configPath -- --custom-flag=value extra-arg 2>/dev/null"
        );
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded);
        $command = $decoded['jobs'][0]['command'];
        $this->assertStringContainsString('--custom-flag=value', $command);
        $this->assertStringContainsString('extra-arg', $command);
    }

    /**
     * 4.1 — each argument after `--` reaches the tool as it was typed, as one
     * argument. They used to be joined with spaces and appended as they came,
     * so `sh` read them a second time: `-- --filter='A|B'` ran a pipe into a
     * command called `B`, and an argument with a space became two. The job
     * logs every argument it receives; the witness is what an executed
     * argument would leave behind.
     *
     * @test
     */
    public function job_hands_each_extra_argument_to_the_tool_as_it_was_typed(): void
    {
        $log = getcwd() . '/' . self::TESTS_PATH . '/args.log';
        $witness = getcwd() . '/alfil-release-passthrough-witness';
        file_put_contents(
            self::TESTS_PATH . '/args.sh',
            "for arg in \"\$@\"; do printf '[%s]\\n' \"\$arg\" >> $log; done\n"
        );
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['show']]])
            ->setV3Jobs(['show' => ['type' => 'custom', 'script' => 'sh ' . self::TESTS_PATH . '/args.sh']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $arguments = ['--filter=A|B', 'two words', "it's", '$(touch ' . basename($witness) . ')', '', 'plain'];
        $typed = implode(' ', array_map('escapeshellarg', $arguments));
        $output = [];

        try {
            exec("$this->alfil job show --config=$this->configPath -- $typed 2>&1", $output, $exitCode);

            $this->assertSame(0, $exitCode, implode("\n", $output));
            $this->assertSame(
                "[--filter=A|B]\n[two words]\n[it's]\n[\$(touch " . basename($witness) . ")]\n[]\n[plain]\n",
                (string) file_get_contents($log)
            );
            $this->assertFileDoesNotExist($witness, 'An argument was executed by the shell.');
        } finally {
            @unlink($witness);
        }
    }
}
