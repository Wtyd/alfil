<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * @group release
 */
class FlowReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';

        $this->configurationFileBuilder->enableV3Mode();

        file_put_contents(
            $this->configPath,
            $this->configurationFileBuilder->buildV3Php()
        );
    }

    /**
     * Runs Alfil in a repository of its own, with one commit in `master`. What
     * is staged in the project's, and what its branch changes, depends on the
     * moment.
     */
    private function passthruInSandbox(string $arguments, string $before = 'true'): int
    {
        $command = realpath($this->alfil) . " $arguments --config=" . realpath($this->configPath);
        $this->setUpGitSandbox();
        try {
            passthru("$before && $command", $exitCode);
        } finally {
            $this->tearDownGitSandbox();
        }

        return $exitCode;
    }

    /** @test */
    public function it_executes_flow_with_all_jobs_passing()
    {
        passthru("$this->alfil flow qa --config=$this->configPath", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Results: 2/2 passed', $this->getActualOutput());
    }

    /** @test */
    public function it_exits_with_error_for_undefined_flow()
    {
        passthru("$this->alfil flow nonexistent --config=$this->configPath 2>&1", $exitCode);

        $this->assertNotEquals(0, $exitCode);
        $this->assertStringContainsString('is not defined', $this->getActualOutput());
    }

    /** @test */
    public function it_shows_available_flows_when_undefined()
    {
        passthru("$this->alfil flow nonexistent --config=$this->configPath 2>&1", $exitCode);

        $this->assertNotEquals(0, $exitCode);
        $this->assertStringContainsString('Available flows', $this->getActualOutput());
    }

    /** @test */
    public function it_excludes_jobs_via_cli()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['pass_job', 'fail_job']]])
            ->setV3Jobs([
                'pass_job' => ['type' => 'custom', 'script' => 'echo pass'],
                'fail_job' => ['type' => 'custom', 'script' => 'echo fail && exit 1'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --exclude-jobs=fail_job --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertSame(['pass_job'], array_column($decoded['jobs'], 'name'));
    }

    /** @test */
    public function it_skips_accelerable_jobs_in_fast_mode_when_no_staged_files()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_job']]])
            ->setV3Jobs([
                'lint_job' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $this->assertSame(0, $this->passthruInSandbox('flow qa --fast'));
        $this->assertStringContainsString('⏩', $this->getActualOutput(), 'skip glyph must appear on stdout for fast-mode no-match');
        $this->assertStringContainsString('no changes to validate', $this->getActualOutput());
    }

    /** @test */
    public function it_outputs_json_format()
    {
        passthru("$this->alfil flow qa --format=json --config=$this->configPath", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $decoded = json_decode($output, true);
        $this->assertNotNull($decoded, 'Output is not valid JSON: ' . $output);
        $this->assertEquals('qa', $decoded['flow']);
    }

    /** @test */
    public function it_outputs_junit_format()
    {
        passthru("$this->alfil flow qa --format=junit --config=$this->configPath", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('<?xml', $output);
        $this->assertStringContainsString('<testsuite', $output);
        $this->assertStringContainsString('<testcase', $output);
    }

    /** @test */
    public function it_applies_fail_fast_via_cli()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['pass_job', 'fail_job', 'skip_job']]])
            ->setV3Jobs([
                'pass_job' => ['type' => 'custom', 'script' => 'echo pass'],
                'fail_job' => ['type' => 'custom', 'script' => 'echo fail && exit 1'],
                'skip_job' => ['type' => 'custom', 'script' => 'echo should-not-run'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --fail-fast --config=$this->configPath 2>&1", $exitCode);

        $this->assertNotEquals(0, $exitCode);
        $this->assertStringContainsString('skipped by fail-fast', $this->getActualOutput());
    }

    /**
     * As the system does when it runs out of memory. Up to 4.1 the run ended
     * there: the next jobs did not run and there was no report.
     *
     * @test
     */
    public function it_goes_on_with_the_next_job_when_a_signal_kills_one()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['killed', 'next']]])
            ->setV3Jobs([
                'killed' => ['type' => 'custom', 'script' => 'kill -9 $$'],
                'next'   => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $jobs = json_decode($this->getActualOutput(), true)['jobs'] ?? [];
        $this->assertSame(['killed' => 137, 'next' => 0], array_column($jobs, 'exitCode', 'name'));
    }

    /**
     * Factor table: factors-regressions.md, 10.
     *
     * @test
     * @dataProvider oneJobAtATimeAndInThePool
     */
    public function a_tool_that_cannot_run_or_dies_fails_its_job_and_no_other(int $processes): void
    {
        $tools = ['missing' => 127, 'not-executable' => 126, 'killed' => 137, 'fatal-error' => 255];
        file_put_contents(self::TESTS_PATH . '/not-executable', "#!/bin/sh\n");
        foreach (['killed', 'fatal-error'] as $tool) {
            file_put_contents(self::TESTS_PATH . "/$tool", "#!/bin/sh\nexit $tools[$tool]\n");
            chmod(self::TESTS_PATH . "/$tool", 0755);
        }
        $jobs = $expected = [];
        foreach (['phpcs', 'phpcbf'] as $type) {
            foreach ($tools as $tool => $toolExitCode) {
                $jobs["$type-$tool"] = [
                    'type'            => $type,
                    'executable-path' => self::TESTS_PATH . "/$tool",
                    'paths'           => [self::TESTS_PATH . '/src'],
                ];
                $expected["$type-$tool"] = [false, $toolExitCode, false];
            }
        }
        $jobs['the-other'] = ['type' => 'custom', 'script' => 'true'];
        $expected['the-other'] = [true, 0, false];
        $this->configurationFileBuilder->setV3Flows(['qa' => ['jobs' => array_keys($jobs)]])->setV3Jobs($jobs);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --processes=$processes --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $ended = array_fill_keys(array_keys($expected), null);
        foreach (json_decode($this->getActualOutput(), true)['jobs'] as $job) {
            $ended[$job['name']] = [$job['success'], $job['exitCode'], $job['fixApplied']];
        }
        $this->assertSame($expected, $ended);
    }

    /** @return array<string, array{int}> */
    public function oneJobAtATimeAndInThePool(): array
    {
        return [
            'one job at a time' => [1],
            'in the pool'       => [4],
        ];
    }

    /** @test */
    public function it_applies_only_jobs_filter()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'echo job-a-output'],
                'job_b' => ['type' => 'custom', 'script' => 'echo job-b-output && exit 1'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --only-jobs=job_a --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertSame(['job_a'], array_column($decoded['jobs'], 'name'));
    }

    /** @test */
    public function it_shows_commands_in_dry_run()
    {
        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        // 5-space indent matches the dry-run renderer; tighter than a bare
        // 'true' substring (which can appear in headers like fail-fast=true).
        $this->assertStringContainsString("     true\n", $output);
        $this->assertStringContainsString('0ms', $output);
    }

    /**
     * 3.6 — a full dry-run emits the COMPLETE plan over the .phar: every declared
     * job is present, the envelope stamps `dryRun: true`, no job is marked
     * skipped, and each job carries its resolved `command`. This is the `full`
     * row of the dry-run decision table and guards that the `dryRun` payload
     * field is embedded in the bundled binary.
     *
     * @test
     */
    public function dry_run_full_plan_emits_every_job_with_command_and_no_skips()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_a', 'lint_b']]])
            ->setV3Jobs([
                'lint_a' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
                'lint_b' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['dryRun'], 'a dry-run envelope must stamp dryRun: true');
        $this->assertSame('full', $decoded['executionMode']);

        $this->assertSame(['lint_a', 'lint_b'], array_column($decoded['jobs'], 'name'), 'dry-run must list the full plan');
        foreach ($decoded['jobs'] as $job) {
            $this->assertFalse($job['skipped'], "{$job['name']} must not be skipped in a full dry-run");
            $this->assertNotSame('', (string) $job['command'], "{$job['name']} must carry its resolved command");
        }
    }

    /**
     * 3.6 (headline) — `--fast --dry-run` on a clean tree used to produce an
     * EMPTY payload: the mode discarded every accelerable job and the dry-run
     * omitted discarded jobs. It now reaches parity with a real `--fast` run —
     * every discarded job surfaces as `skipped: true` with its reason, while the
     * envelope still stamps `dryRun: true` and the real `executionMode`. This is
     * the pathogenic `fast` row of the dry-run decision table.
     *
     * @test
     */
    public function fast_dry_run_lists_discarded_accelerable_jobs_as_skipped_with_reason()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_a', 'lint_b']]])
            ->setV3Jobs([
                'lint_a' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
                'lint_b' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $this->assertSame(0, $this->passthruInSandbox('flow qa --fast --dry-run --format=json 2>/dev/null'));
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['dryRun'], 'a dry-run envelope must stamp dryRun: true');
        $this->assertSame('fast', $decoded['executionMode'], 'executionMode must reflect --fast, not full');

        $this->assertSame(['lint_a', 'lint_b'], array_column($decoded['jobs'], 'name'), 'discarded jobs must still appear in the dry-run plan');
        $this->assertSame(2, $decoded['skipped'], 'both accelerable jobs are discarded on a clean tree');
        foreach ($decoded['jobs'] as $job) {
            $this->assertTrue($job['skipped'], "{$job['name']} must be skipped in fast mode with no staged files");
            $this->assertSame('no changes to validate', $job['skipReason']);
        }
    }

    /** @test */
    public function it_shows_monitor_report()
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => false, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'true'],
                'job_b' => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --monitor --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('Thread monitor', $this->getActualOutput());
    }

    /**
     * 4.1 — under a format whose stdout is one parseable document, the monitor
     * report goes to stderr. It used to be appended to stdout after the payload,
     * and `--format=json --monitor` no longer parsed. Measured on the real
     * streams of the binary, which is the only place they are two.
     *
     * @test
     * @dataProvider commandsWithAPayloadOnStdout
     */
    public function monitor_report_leaves_the_stdout_payload_parseable(string $command, string $format): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => false, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'true'],
                'job_b' => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $stderrFile = (string) tempnam(sys_get_temp_dir(), 'alfil-monitor-');

        try {
            $stdout = [];
            exec("$this->alfil $command qa --format=$format --monitor --config=$this->configPath 2> $stderrFile", $stdout, $exitCode);
            $payload = implode("\n", $stdout);

            $this->assertSame(0, $exitCode);
            $this->assertStringNotContainsString('Thread monitor', $payload);
            $this->assertStringContainsString('Thread monitor: peak', (string) file_get_contents($stderrFile));
            if ($format === 'junit') {
                $this->assertNotFalse(@simplexml_load_string($payload), 'stdout must be well-formed XML');
            } else {
                $this->assertIsArray(json_decode($payload, true), 'stdout must be a single JSON document');
            }
        } finally {
            @unlink($stderrFile);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsWithAPayloadOnStdout(): array
    {
        return [
            'flow · json'   => ['flow', 'json'],
            'flow · junit'  => ['flow', 'junit'],
            'flow · sarif'  => ['flow', 'sarif'],
            'flows · json'  => ['flows', 'json'],
        ];
    }

    /** @test */
    public function it_applies_processes_override()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'true'],
                'job_b' => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --processes=2 --monitor --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('budget: 2', $this->getActualOutput());
    }

    /**
     * Every flag that falls back when its value is of no use, all in one run:
     * each one says so, and what the configuration declares stays in force.
     *
     * @test
     */
    public function a_flag_with_an_unusable_value_is_reported_and_the_configured_one_stands(): void
    {
        $timeBudget = ['warn-after' => 700, 'fail-after' => 800];
        $memoryBudget = ['warn-above' => 7000, 'fail-above' => 8000];
        $this->configurationFileBuilder
            ->setV3GlobalOptions([
                'processes'     => 2,
                'allocator'     => 'greedy',
                'time-budget'   => $timeBudget,
                'memory-budget' => $memoryBudget,
            ])
            ->setV3Flows(['qa' => ['jobs' => ['job_a']]])
            ->setV3Jobs(['job_a' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $stderr = self::TESTS_PATH . '/stderr.txt';

        exec(
            "$this->alfil flow qa --format=json --stats --config=$this->configPath"
            . ' --processes=0 --allocator=random --warn-after=0 --fail-after=-5'
            . " --memory-warn-above=lots --memory-fail-above=1.5 --stats-sort=size 2>$stderr",
            $output,
            $exitCode
        );
        $options = json_decode(implode("\n", $output), true)['effectiveOptions'];

        $this->assertSame(0, $exitCode);
        $this->assertEqualsCanonicalizing([
            "Warning: --processes expects a positive integer; got '0'. Ignoring.",
            "Warning: --allocator expects one of: fifo, greedy (got 'random'). Ignoring.",
            "Warning: --warn-after expects a positive integer (seconds); got '0'. Ignoring.",
            "Warning: --fail-after expects a positive integer (seconds); got '-5'. Ignoring.",
            "Warning: --memory-warn-above expects a positive integer (MB); got 'lots'. Ignoring.",
            "Warning: --memory-fail-above expects a positive integer (MB); got '1.5'. Ignoring.",
            "Warning: --stats-sort expects one of: exec, name, type (got 'size'). Falling back to exec.",
        ], file($stderr, FILE_IGNORE_NEW_LINES));
        $this->assertSame(2, $options['processes']['value']);
        $this->assertSame('greedy', $options['allocator']['value']);
        $this->assertSame(array_values($timeBudget), array_values($options['timeBudget']['value']));
        $this->assertSame(array_values($memoryBudget), array_values($options['memoryBudget']['value']));
    }

    /**
     * A job that asks for more than the whole budget takes all of it and runs. If
     * it never fitted the run would wait for ever, or leave it out and end well.
     *
     * @test
     * @dataProvider commandsThatAdmitJobsByTheirCost
     *
     * @param string[] $command
     */
    public function a_job_larger_than_the_budget_runs_all_the_same(array $command): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => 3])
            ->setV3Flows(['qa' => ['jobs' => ['many_cores', 'much_memory', 'small']]])
            ->setV3Jobs([
                'many_cores'  => ['type' => 'custom', 'script' => 'true', 'cores' => 8],
                'much_memory' => ['type' => 'custom', 'script' => 'true', 'memory' => 5000],
                'small'       => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $process = new Process(array_merge([$this->alfil], $command, ['--format=json', "--config=$this->configPath"]));
        $process->setTimeout(30);
        $process->run();
        $skipReasons = array_column(json_decode($process->getOutput(), true)['jobs'], 'skipReason', 'name');
        ksort($skipReasons);

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame(['many_cores' => null, 'much_memory' => null, 'small' => null], $skipReasons);
    }

    public function commandsThatAdmitJobsByTheirCost(): array
    {
        return [
            'cores'                         => [['flow', 'qa', '--stats']],
            'memory over the warning limit' => [['flow', 'qa', '--memory-warn-above=1000']],
            'memory over the failure limit' => [['flow', 'qa', '--memory-fail-above=1000']],
            'memory, first that fits'       => [['flow', 'qa', '--memory-warn-above=1000', '--allocator=greedy']],
            'memory, several flows'         => [['flows', 'qa', '--memory-warn-above=1000']],
        ];
    }

    /** @test */
    public function it_runs_custom_job_with_script()
    {
        $witness = self::TESTS_PATH . '/custom.log';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['audit']]])
            ->setV3Jobs([
                'audit' => ['type' => 'custom', 'script' => "echo custom-ok > $witness"],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringEqualsFile($witness, "custom-ok\n");
    }

    /** @test */
    public function it_runs_custom_job_with_executable_path_and_paths()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint']]])
            ->setV3Jobs([
                'lint' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                    'other-arguments' => '--checked',
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('/bin/echo src --checked', $this->getActualOutput());
    }

    /** @test */
    public function it_strips_ansi_from_junit_output()
    {
        file_put_contents(
            self::TESTS_PATH . '/src/File.php',
            $this->phpFileBuilder->build()
        );

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'phpstan', 'level' => 0, 'paths' => [self::TESTS_PATH . '/src']],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        // Discard stderr: in v3.2 structured formats route progress to stderr;
        // mixing it into stdout would pollute the JUnit XML with ANSI escapes.
        passthru("$this->alfil flow qa --format=junit --config=$this->configPath 2>/dev/null", $exitCode);

        $output = $this->getActualOutput();
        $this->assertStringNotContainsString("\e[", $output);
    }

    /** @test */
    public function parallel_fail_fast_reports_in_flight_jobs()
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => false, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['fast_fail', 'slow_job', 'queued_job']]])
            ->setV3Jobs([
                'fast_fail' => ['type' => 'custom', 'script' => 'echo "fast output" && exit 1'],
                'slow_job'  => ['type' => 'custom', 'script' => 'echo "slow output" && sleep 5'],
                'queued_job' => ['type' => 'custom', 'script' => 'echo "should not run"'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --fail-fast --config=$this->configPath 2>&1", $exitCode);

        $output = $this->getActualOutput();

        $this->assertNotEquals(0, $exitCode);
        // The in-flight job (slow_job) must appear in the output, not vanish
        $this->assertStringContainsString('fast_fail', $output);
        $this->assertStringContainsString('slow_job', $output);
        // The queued job should be skipped
        $this->assertStringContainsString('skipped by fail-fast', $output);
    }

    /** @test */
    public function parallel_fail_fast_json_includes_in_flight_jobs()
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => false, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['fast_fail', 'slow_job']]])
            ->setV3Jobs([
                'fast_fail' => ['type' => 'custom', 'script' => 'echo "fail" && exit 1'],
                'slow_job'  => ['type' => 'custom', 'script' => 'echo "slow" && sleep 5'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        // Discard stderr: in v3.2 structured formats route progress to stderr;
        // mixing it into stdout would break json_decode.
        passthru("$this->alfil flow qa --fail-fast --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $output = $this->getActualOutput();
        $decoded = json_decode($output, true);

        $this->assertNotNull($decoded, 'Output is not valid JSON: ' . $output);
        $this->assertCount(2, $decoded['jobs'], 'Both jobs (failed + terminated) must appear in JSON');

        $jobNames = array_column($decoded['jobs'], 'name');
        $this->assertContains('fast_fail', $jobNames);
        $this->assertContains('slow_job', $jobNames);
    }

    /**
     * Only the queue is skipped: the job in flight ends by itself, where 3.3.1
     * killed it. Sampling and a memory budget go through other branches of the
     * loop that waits for it.
     *
     * @test
     * @group slow
     * @dataProvider commandsThatWaitForTheJobInFlight
     */
    public function parallel_fail_fast_lets_the_job_in_flight_finish(string $command): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => true, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['failing', 'in_flight', 'queued']]])
            ->setV3Jobs([
                'failing'   => ['type' => 'custom', 'script' => 'false'],
                'in_flight' => ['type' => 'custom', 'script' => 'echo starts; sleep 0.3; echo ends'],
                'queued'    => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        exec("$this->alfil $command --format=json --config=$this->configPath 2>/dev/null", $output, $exitCode);
        $jobs = array_column(json_decode(implode("\n", $output), true)['jobs'], null, 'name');

        $this->assertSame(1, $exitCode);
        $this->assertSame([true, "starts\nends\n"], [$jobs['in_flight']['success'], $jobs['in_flight']['output']]);
        $this->assertSame('skipped by fail-fast', $jobs['queued']['skipReason']);
    }

    public function commandsThatWaitForTheJobInFlight(): array
    {
        return [
            'flow'                      => ['flow qa'],
            'flows'                     => ['flows qa'],
            'flow with --stats'         => ['flow qa --stats'],
            'flow with a memory budget' => ['flow qa --memory-warn-above=9000'],
        ];
    }

    /**
     * Two jobs that end between two polls are read together, and fail-fast stopped
     * reading at the one that failed: in 3.5.1 the other was in no report. The
     * pool polls every 10 ms, so both wait for less than that.
     *
     * @test
     */
    public function parallel_fail_fast_reports_the_job_that_ends_along_with_the_failed_one(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['fail-fast' => true, 'processes' => 2])
            ->setV3Flows(['qa' => ['jobs' => ['failing', 'passing']]])
            ->setV3Jobs([
                'failing' => ['type' => 'custom', 'script' => 'sleep 0.005; false'],
                'passing' => ['type' => 'custom', 'script' => 'sleep 0.005'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        exec("$this->alfil flow qa --format=json --config=$this->configPath 2>/dev/null", $output, $exitCode);
        $success = array_column(json_decode(implode("\n", $output), true)['jobs'], 'success', 'name');
        ksort($success);

        $this->assertSame(1, $exitCode);
        $this->assertSame(['failing' => false, 'passing' => true], $success);
    }

    /** @test */
    public function it_accepts_fast_branch_flag()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['check']]])
            ->setV3Jobs([
                'check' => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --fast-branch --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        // Not whether the job ran: that depends on what this repository has changed.
        $this->assertSame('fast-branch', $decoded['executionMode']);
    }

    /** @test */
    public function it_skips_accelerable_jobs_in_fast_branch_when_no_diff_files_match()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_job']]])
            ->setV3Jobs([
                'lint_job' => [
                    'type' => 'custom',
                    'executable-path' => 'true',
                    'paths' => ['nonexistent_test_path_xyz'],
                    'accelerable' => true,
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $commitElsewhere = 'git checkout -q -b topic && touch elsewhere.php && git add elsewhere.php && git commit -q -m topic';
        $this->assertSame(0, $this->passthruInSandbox('flow qa --fast-branch', $commitElsewhere));
        $this->assertStringContainsString('⏩', $this->getActualOutput(), 'skip glyph must appear on stdout for fast-branch no-match');
        $this->assertStringContainsString('no staged files match', $this->getActualOutput());
    }

    /** @test */
    public function it_resolves_job_inheritance_with_extends()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'base_lint' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'other-arguments' => '--lint',
                ],
                'lint_src' => [
                    'extends' => 'base_lint',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('/bin/echo src --lint', $this->getActualOutput());
    }
}
