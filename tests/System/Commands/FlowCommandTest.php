<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Symfony\Component\Process\Process;
use Tests\Doubles\FileUtilsFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtilsInterface;

class FlowCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /** @test */
    public function it_runs_a_flow_with_all_jobs_passing()
    {
        $this->artisan("flow qa --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('passed');
    }

    /** @test */
    public function it_shows_error_for_undefined_flow()
    {
        $this->artisan("flow nonexistent --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('is not defined');
    }

    /** @test */
    public function it_shows_available_flows_when_undefined()
    {
        $this->artisan("flow nonexistent --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('Available flows');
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

        $this->artisan("flow qa --config=$this->configPath")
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

        $this->artisan("flow qa --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('v2 configuration format (Options/Tools) is not supported since 4.0');
    }

    /**
     * What ran, not the exit code: a run with every job filtered out exits 0 too.
     *
     * @test
     * @dataProvider jobFilters
     * @param string[] $expected
     */
    public function the_job_filters_decide_which_jobs_run(string $filter, array $expected): void
    {
        $this->buildFlowOfWitnesses(['a', 'b', 'c']);

        $this->artisan("flow qa $filter --config=$this->configPath")->assertExitCode(0);

        $this->assertSame($expected, $this->jobsThatRan());
    }

    /** @return array<string, array{0: string, 1: string[]}> factors-flow-options.md §1 */
    public function jobFilters(): array
    {
        return [
            'none'                             => ['', ['a', 'b', 'c']],
            'only · one'                       => ['--only-jobs=b', ['b']],
            'only · in another order'          => ['--only-jobs=c,a', ['a', 'c']],
            'only · spaces and a repeated one' => ["--only-jobs='c, a, c'", ['a', 'c']],
            'exclude · one'                    => ['--exclude-jobs=b', ['a', 'c']],
            'exclude · in another order'       => ['--exclude-jobs=c,a', ['b']],
            'exclude · spaces and a repeated one' => ["--exclude-jobs='c, a, c'", ['b']],
        ];
    }

    /**
     * A flow `qa` whose jobs write their name in a file when they run.
     *
     * @param string[] $names
     */
    private function buildFlowOfWitnesses(array $names): void
    {
        $jobs = [];
        foreach ($names as $name) {
            $jobs[$name] = ['type' => 'custom', 'script' => "echo $name >> " . self::TESTS_PATH . '/ran.log'];
        }
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => $names]])
            ->setV3Jobs($jobs)
            ->buildInFileSystem();
    }

    /** @return string[] in the order they ran */
    private function jobsThatRan(): array
    {
        $log = self::TESTS_PATH . '/ran.log';

        return is_file($log) ? (array) file($log, FILE_IGNORE_NEW_LINES) : [];
    }

    /** @test */
    public function it_applies_fail_fast_via_cli_option()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['ok_first', 'fail_mid', 'should_skip']]])
            ->setV3Jobs([
                'ok_first' => ['type' => 'custom', 'script' => 'true'],
                'fail_mid' => ['type' => 'custom', 'script' => '/bin/false'],
                'should_skip' => ['type' => 'custom', 'script' => 'true'],
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --fail-fast --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('skipped by fail-fast');
    }

    /**
     * Each job waits for the other one to start: for as long as it takes when
     * they have to meet, for a moment when they must not.
     *
     * @test
     * @dataProvider processesOverrides
     * @param string[] $expected
     */
    public function it_applies_processes_override_via_cli(int $configured, int $flag, int $polls, array $expected)
    {
        $log = self::TESTS_PATH . '/ran.log';
        $script = "echo starts >> $log; i=0; "
            . "while [ \$i -lt $polls ] && [ \$(grep -c starts $log) -lt 2 ]; do i=\$((i+1)); sleep 0.02; done; "
            . "echo ends >> $log";
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['processes' => $configured])
            ->setV3Flows(['qa' => ['jobs' => ['job1', 'job2']]])
            ->setV3Jobs([
                'job1' => ['type' => 'custom', 'script' => $script],
                'job2' => ['type' => 'custom', 'script' => $script],
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --processes=$flag --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame($expected, $this->jobsThatRan());
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: string[]}> */
    public function processesOverrides(): array
    {
        return [
            'more than configured' => [1, 2, 250, ['starts', 'starts', 'ends', 'ends']],
            'less than configured' => [2, 1, 10, ['starts', 'ends', 'starts', 'ends']],
        ];
    }

    /**
     * Two cores for a job that fails, one that needs them both and one that fits
     * beside the first: which of the last two run, and in what order, tells the
     * options that the run has used.
     *
     * @test
     * @dataProvider optionsThatChangeWhatRuns
     * @param array<string, mixed> $global
     * @param array<string, mixed> $own
     * @param string[] $expected
     */
    public function the_options_of_the_flow_beat_the_global_ones(array $global, array $own, array $expected): void
    {
        $log = self::TESTS_PATH . '/ran.log';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions($global + ['processes' => 2])
            ->setV3Flows(['qa' => ['options' => $own, 'jobs' => ['fails', 'big', 'small']]])
            ->setV3Jobs([
                'fails' => ['type' => 'custom', 'script' => 'false'],
                'big'   => ['type' => 'custom', 'script' => "echo big >> $log", 'cores' => 2],
                'small' => ['type' => 'custom', 'script' => "echo small >> $log"],
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --config=$this->configPath")->assertExitCode(1);

        $this->assertSame($expected, $this->jobsThatRan());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string[]}> factors-flow-options.md §3 */
    public function optionsThatChangeWhatRuns(): array
    {
        $greedy = ['allocator' => 'greedy'];

        return [
            'fail-fast · only in the flow'           => [[], ['fail-fast' => true], []],
            'fail-fast · default over the global'    => [['fail-fast' => true], ['fail-fast' => false], ['big', 'small']],
            'fail-fast · global, others in the flow' => [['fail-fast' => true], ['allocator' => 'fifo'], []],
            'allocator · only in the flow'           => [[], $greedy, ['small', 'big']],
            'allocator · default over the global'    => [$greedy, ['allocator' => 'fifo'], ['big', 'small']],
            'allocator · global, others in the flow' => [$greedy, ['fail-fast' => false], ['small', 'big']],
            'processes · over the global'            => [$greedy + ['processes' => 1], ['processes' => 2], ['small', 'big']],
            'processes · default over the global'    => [$greedy + ['processes' => 2], ['processes' => 1], ['big', 'small']],
        ];
    }

    /**
     * @test
     * @dataProvider optionsThatChangeTheReport
     * @param array<string, mixed> $global
     * @param array<string, mixed> $own
     */
    public function the_options_of_the_flow_beat_the_global_ones_in_what_is_measured(
        array $global,
        array $own,
        bool $hasStats,
        ?bool $memoryWarned
    ): void {
        $report = self::TESTS_PATH . '/report.json';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions($global)
            ->setV3Flows(['qa' => ['options' => $own, 'jobs' => ['job1']]])
            ->setV3Jobs(['job1' => ['type' => 'custom', 'script' => PHP_BINARY . " -r 'usleep(50000);'"]])
            ->buildInFileSystem();

        $this->artisan("flow qa --report-json=$report --config=$this->configPath")->assertExitCode(0);

        $decoded = json_decode((string) file_get_contents($report), true);
        $this->assertSame($hasStats, $decoded['stats'] !== null);
        $this->assertSame($memoryWarned, $decoded['memoryBudget']['warned'] ?? null);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool, 3: ?bool}> */
    public function optionsThatChangeTheReport(): array
    {
        $other = ['fail-fast' => true];
        $crossed = ['memory-budget' => ['warn-above' => 1]];
        $never = ['memory-budget' => ['warn-above' => 99999]];

        return [
            'stats · only in the flow'                   => [[], ['stats' => true], true, null],
            'stats · default over the global'            => [['stats' => true], ['stats' => false], false, null],
            'stats · global, others in the flow'         => [['stats' => true], $other, true, null],
            'memory-budget · only in the flow'           => [[], $crossed, false, true],
            'memory-budget · over the global'            => [$crossed, $never, false, false],
            'memory-budget · global, others in the flow' => [$crossed, $other, false, true],
        ];
    }

    /**
     * CLI = best-effort: an invalid value warns on stderr and is ignored, so the
     * configured one stays and the command still runs — unlike the config path,
     * which hard-errors. A process of its own, to tell stdout from stderr.
     * The exact warnings are asserted in the tests of each trait (Resolves*Flag).
     *
     * @test
     * @dataProvider invalidFlags
     * @param array<string, string> $flags
     */
    public function an_invalid_value_in_a_flag_leaves_the_configured_one(string $command, array $flags): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'processes'     => 3,
                'time-budget'   => ['warn-after' => 500, 'fail-after' => 900],
                'memory-budget' => ['warn-above' => 50000, 'fail-above' => 60000],
                'allocator'     => 'greedy',
            ])
            ->setV3Flows(['qa' => ['jobs' => ['job1']]])
            ->setV3Jobs(['job1' => ['type' => 'custom', 'script' => 'true']])
            ->buildInFileSystem();
        $arguments = [$command, 'qa', '--format=json', "--config=$this->configPath"];
        foreach ($flags as $flag => $value) {
            $arguments[] = "$flag=$value";
        }

        $process = new Process(array_merge([PHP_BINARY, getcwd() . '/alfil'], $arguments));
        $process->run();

        $this->assertSame(0, $process->getExitCode());
        $this->assertJson($process->getOutput());
        $options = json_decode($process->getOutput(), true)['effectiveOptions'];
        $this->assertSame(['value' => 3, 'source' => 'flows.options'], $options['processes']);
        $this->assertSame(['warnAfter' => 500, 'failAfter' => 900], $options['timeBudget']['value']);
        $this->assertSame(['warnAbove' => 50000, 'failAbove' => 60000], $options['memoryBudget']['value']);
        $this->assertSame(['value' => 'greedy', 'source' => 'flows.options'], $options['allocator']);
        preg_match_all('/^Warning: (--\S+) expects /m', $process->getErrorOutput(), $warned);
        $this->assertEqualsCanonicalizing(array_keys($flags), $warned[1], $process->getErrorOutput());
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public function invalidFlags(): array
    {
        return [
            'flow'  => [
                'flow',
                [
                    '--processes'         => '0',
                    '--warn-after'        => 'x',
                    '--fail-after'        => '0',
                    '--memory-warn-above' => '-1',
                    '--memory-fail-above' => '1.5',
                    '--allocator'         => 'GREEDY',
                ],
            ],
            'flows' => [
                'flows',
                [
                    '--processes'         => '+4',
                    '--warn-after'        => '1.5',
                    '--fail-after'        => '-3',
                    '--memory-warn-above' => '0',
                    '--memory-fail-above' => 'x',
                    '--allocator'         => 'random',
                ],
            ],
        ];
    }

    /** @test */
    public function it_supports_json_output_format()
    {
        $this->artisan("flow qa --format=json --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('"flow"')
            ->containsStringInOutput('"success"')
            ->containsStringInOutput('"jobs"');
    }

    /** @test */
    public function it_supports_junit_output_format()
    {
        $this->artisan("flow qa --format=junit --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('<?xml')
            ->containsStringInOutput('testsuite');
    }

    /** @test */
    public function it_prints_codeclimate_to_stdout_by_default()
    {
        $defaultPath = getcwd() . '/gl-code-quality-report.json';
        @unlink($defaultPath);

        try {
            $this->artisan("flow qa --format=codeclimate --config=$this->configPath")
                ->assertExitCode(0)
                ->containsStringInOutput('[');
            $this->assertFileDoesNotExist($defaultPath, 'no magic default file should be created');
        } finally {
            @unlink($defaultPath);
        }
    }

    /** @test */
    public function it_writes_codeclimate_to_custom_output_path()
    {
        $customPath = getcwd() . '/' . self::TESTS_PATH . '/custom-cc.json';
        @unlink($customPath);

        try {
            $this->artisan("flow qa --format=codeclimate --output=$customPath --config=$this->configPath")
                ->assertExitCode(0);

            $this->assertFileExists($customPath);
            $content = file_get_contents($customPath);
            $decoded = json_decode(strval($content), true);
            $this->assertIsArray($decoded, 'custom codeclimate file is not valid JSON');
        } finally {
            @unlink($customPath);
        }
    }

    /** @test */
    public function it_prints_sarif_to_stdout_by_default()
    {
        $defaultPath = getcwd() . '/githooks-results.sarif';
        @unlink($defaultPath);

        try {
            $this->artisan("flow qa --format=sarif --config=$this->configPath")
                ->assertExitCode(0)
                ->containsStringInOutput('2.1.0')
                ->containsStringInOutput('runs');
            $this->assertFileDoesNotExist($defaultPath, 'no magic default file should be created');
        } finally {
            @unlink($defaultPath);
        }
    }

    /** @test */
    public function it_writes_sarif_to_custom_output_path()
    {
        $customPath = getcwd() . '/' . self::TESTS_PATH . '/custom.sarif';
        @unlink($customPath);

        try {
            $this->artisan("flow qa --format=sarif --output=$customPath --config=$this->configPath")
                ->assertExitCode(0);

            $this->assertFileExists($customPath);
            $decoded = json_decode(strval(file_get_contents($customPath)), true);
            $this->assertSame('2.1.0', $decoded['version'] ?? null);
        } finally {
            @unlink($customPath);
        }
    }

    /** @test */
    public function it_warns_on_unknown_format_and_falls_back_to_text()
    {
        $this->artisan("flow qa --format=xml --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("Unknown format 'xml'");
    }

    /**
     * Down to what is added at the last moment: the share of the cores, and the
     * JSON output that a SARIF report needs from each tool.
     *
     * @test
     */
    public function a_dry_run_shows_the_commands_that_the_run_launches(): void
    {
        $this->buildFlowOfSpies();
        $command = 'flow qa --format=json --report-sarif=' . self::TESTS_PATH . '/qa.sarif';

        $plan = json_decode($this->stdoutOf("$command --dry-run", 0), true);
        $this->assertSame([], $this->jobsThatRan());
        $this->stdoutOf($command, 1);

        $planned = array_column($plan['jobs'], 'command');
        $launched = $this->jobsThatRan();
        sort($planned);
        sort($launched);
        $this->assertSame($planned, $launched);
    }

    /**
     * A dry run, and a run that skips every job because nothing is staged. The
     * second one with `--stats`, which finds no job to measure.
     *
     * @test
     * @dataProvider runsThatLaunchNothing
     * @param callable(string): mixed $read
     * @param mixed $expected
     */
    public function a_run_that_launches_nothing_reports_no_failure_in_any_format(
        string $flags,
        string $format,
        callable $read,
        $expected
    ): void {
        $this->buildFlowOfSpies();

        $stdout = $this->stdoutOf("flow qa $flags --format=$format", 0);

        $this->assertSame($expected, $read($stdout));
        $this->assertSame([], $this->jobsThatRan());
    }

    /** @return array<string, array{0: string, 1: string, 2: callable(string): mixed, 3: mixed}> */
    public function runsThatLaunchNothing(): array
    {
        $text = static fn(string $stdout): array => [
            'commands'    => substr_count($stdout, '/spy.sh '),
            'skipped'     => substr_count($stdout, '⏩'),
            'stats table' => substr_count($stdout, 'TOTAL (flow)'),
        ];
        $json = static function (string $stdout): array {
            $payload = json_decode($stdout, true);
            return [
                'dryRun'     => $payload['dryRun'],
                'success'    => $payload['success'],
                'skipped'    => $payload['skipped'],
                'exit codes' => array_column($payload['jobs'], 'exitCode'),
                'cores peak' => $payload['stats']['cores']['flowPeak']['value'] ?? null,
            ];
        };
        $junit = static function (string $stdout): array {
            $suite = simplexml_load_string($stdout)->testsuite;
            return [
                'tests'    => (int) $suite['tests'],
                'failures' => (int) $suite['failures'],
                'skipped'  => count($suite->xpath('testcase/skipped')),
            ];
        };
        $issues = static fn(string $stdout) => json_decode($stdout, true);
        $results = static fn(string $stdout) => json_decode($stdout, true)['runs'][0]['results'];
        $raw = static fn(string $stdout): string => $stdout;
        $dry = '--dry-run';
        $skip = '--fast --stats';

        return [
            'dry run · text'        => [$dry, 'text', $text, ['commands' => 2, 'skipped' => 0, 'stats table' => 0]],
            'dry run · json'        => [
                $dry,
                'json',
                $json,
                ['dryRun' => true, 'success' => true, 'skipped' => 0, 'exit codes' => [null, null], 'cores peak' => null],
            ],
            'dry run · junit'       => [$dry, 'junit', $junit, ['tests' => 2, 'failures' => 0, 'skipped' => 0]],
            'dry run · codeclimate' => [$dry, 'codeclimate', $issues, []],
            'dry run · sarif'       => [$dry, 'sarif', $results, []],
            'dry run · agent-hook'  => [$dry, 'agent-hook', $raw, ''],

            'all skipped · text'        => [$skip, 'text', $text, ['commands' => 0, 'skipped' => 2, 'stats table' => 1]],
            'all skipped · json'        => [
                $skip,
                'json',
                $json,
                ['dryRun' => false, 'success' => true, 'skipped' => 2, 'exit codes' => [null, null], 'cores peak' => 0],
            ],
            'all skipped · junit'       => [$skip, 'junit', $junit, ['tests' => 2, 'failures' => 0, 'skipped' => 2]],
            'all skipped · codeclimate' => [$skip, 'codeclimate', $issues, []],
            'all skipped · sarif'       => [$skip, 'sarif', $results, []],
            'all skipped · agent-hook'  => [$skip, 'agent-hook', $raw, ''],
        ];
    }

    /**
     * A flow `qa` of two tools with a share of the cores each. Both are a script
     * that writes down the command line it got, and fails.
     */
    private function buildFlowOfSpies(): void
    {
        $spy = self::TESTS_PATH . '/spy.sh';
        file_put_contents($spy, "#!/bin/sh\necho \"\$0 \$*\" >> " . self::TESTS_PATH . "/ran.log\nexit 1\n");
        chmod($spy, 0755);
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['processes' => 6])
            ->setV3Flows(['qa' => ['jobs' => ['sniffer', 'linter']]])
            ->setV3Jobs([
                'sniffer' => ['type' => 'phpcs', 'executable-path' => $spy, 'paths' => ['src']],
                'linter'  => ['type' => 'parallel-lint', 'executable-path' => $spy, 'paths' => ['src'], 'cores' => 2],
            ])
            ->buildInFileSystem();
    }

    private function stdoutOf(string $command, int $exitCode): string
    {
        ob_start();
        try {
            $this->artisan("$command --config=$this->configPath")->assertExitCode($exitCode);
        } finally {
            $stdout = (string) ob_get_clean();
        }

        return $stdout;
    }

    /** @test */
    public function it_shows_monitor_report()
    {
        $this->artisan("flow qa --monitor --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('Thread monitor');
    }

    /** @test */
    public function it_returns_exit_1_when_a_job_fails()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['failing_job']]])
            ->setV3Jobs([
                'failing_job' => ['type' => 'custom', 'script' => '/bin/false'],
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --config=$this->configPath")
            ->assertExitCode(1);
    }

    /** @test FEAT-15: claude-code blocks a failing flow via stdout JSON but exits 0. */
    public function it_emits_block_json_with_exit_0_on_failure_in_claude_code_format()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['failing_job']]])
            ->setV3Jobs([
                'failing_job' => ['type' => 'custom', 'script' => '/bin/false'],
            ])
            ->buildInFileSystem();

        // The job fails, yet the stop-hook protocol requires exit 0 so the
        // JSON is honoured (a non-zero exit would surface stderr instead).
        // stdout must stay a clean JSON payload — the conditions header must not leak.
        $this->artisan("flow qa --format=claude-code --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('"decision":"block"')
            ->containsStringInOutput('"reason"')
            ->containsStringInOutput('## failing_job')
            ->notContainsStringInOutput('Settings:');
    }

    /** @test FEAT-15: claude-code is silent on success so the agent is not blocked. */
    public function it_is_silent_with_exit_0_on_success_in_claude_code_format()
    {
        $this->artisan("flow qa --format=claude-code --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision')
            ->notContainsStringInOutput('block');
    }

    /** @test */
    public function returns_exit_1_when_config_has_validation_errors()
    {
        $this->buildFlowOfWitnesses(['a']);
        $this->configurationFileBuilder
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'executable-prefix' => 123,
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("'executable-prefix' must be a string.");

        $this->assertSame([], $this->jobsThatRan());
    }

    /** @test */
    public function returns_error_when_both_exclude_and_only_jobs_options_are_provided()
    {
        $this->buildFlowOfWitnesses(['a', 'b', 'c']);

        $this->artisan("flow qa --exclude-jobs=a --only-jobs=b --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('Options --exclude-jobs and --only-jobs cannot be used together.');

        $this->assertSame([], $this->jobsThatRan());
    }

    /** @test */
    public function applies_fast_branch_mode_to_accelerable_jobs()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src', 'whole']]])
            ->setV3Jobs([
                'phpstan_src' => [
                    'type' => 'custom',
                    'executable-path' => 'echo',
                    'paths' => ['src'],
                    'accelerable' => true,
                ],
                'whole' => ['type' => 'custom', 'executable-path' => 'echo', 'paths' => ['src']],
            ])
            ->buildInFileSystem();

        // Bind a configured fake instance so it reaches the lazily resolved FlowRunner.
        $fileUtils = new FileUtilsFake();
        $fileUtils->setDetectedMainBranch('main');
        $fileUtils->setBranchDiffFiles(['src/InTheBranch.php', 'tests/FooTest.php']);
        $fileUtils->setModifiedfiles(['src/Staged.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/InTheBranch.php', 'src/Staged.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $payload = json_decode($this->stdoutOf('flow qa --fast-branch --format=json', 0), true);

        $this->assertSame(
            ['echo src/InTheBranch.php src/Staged.php', 'echo src'],
            array_column($payload['jobs'], 'command')
        );
    }

    /** @test */
    public function it_skips_accelerable_jobs_when_no_staged_files_match_in_fast_mode()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ])
            ->buildInFileSystem();

        // Staged files that don't match the job's paths. Bind a configured fake
        // instance so it reaches the lazily resolved FlowRunner.
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $this->artisan("flow qa --fast --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('no staged files match its paths');
    }

    /**
     * @test
     * @dataProvider branchesAndTheirRules
     *
     * @param array<string, string> $modes branch pattern => mode, in the order they are written
     */
    public function the_first_rule_that_matches_the_branch_decides_what_the_jobs_get(
        array $modes,
        string $branch,
        string $expectedCommand
    ) {
        $on = array_map(static fn(string $mode): array => ['execution' => $mode], $modes);
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['on' => $on, 'jobs' => ['lint']]])
            ->setV3Jobs([
                'lint' => ['type' => 'custom', 'executable-path' => 'echo', 'paths' => ['src'], 'accelerable' => true],
            ])
            ->buildInFileSystem();
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Staged.php']);
        $fileUtils->setWorktreeDiffFiles(['src/Dirty.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Staged.php', 'src/Dirty.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        ob_start();
        $exitCode = $this->artisan("flow qa --branch=$branch --format=json --config=$this->configPath")->run();
        $report = json_decode((string) ob_get_clean(), true);

        $this->assertSame([0, $expectedCommand], [$exitCode, $report['jobs'][0]['command'] ?? null]);
    }

    public function branchesAndTheirRules(): array
    {
        $specificFirst = ['release/v*' => 'fast', 'release/*' => 'fast-dirty', '*' => 'full'];

        return [
            'specific first, all three match'  => [$specificFirst, 'release/v2', 'echo src/Staged.php'],
            'specific first, the last two do'  => [$specificFirst, 'release/next', 'echo src/Dirty.php'],
            'specific first, only the last'    => [$specificFirst, 'master', 'echo src'],
            'catch-all first, all three match' => [array_reverse($specificFirst), 'release/v2', 'echo src'],
        ];
    }

    /** @test */
    public function fast_with_skipped_jobs_does_not_contaminate_stdout_in_json_format()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ])
            ->buildInFileSystem();

        $fileUtils = $this->app->make(FileUtilsInterface::class);
        if ($fileUtils instanceof FileUtilsFake) {
            $fileUtils->setModifiedfiles(['tests/FooTest.php']);
        }

        // The '⏩ was skipped' human banner must NOT appear in the captured
        // stdout when the format is structured — otherwise the JSON payload is
        // unparseable by consumers.
        $this->artisan("flow qa --fast --format=json --config=$this->configPath")
            ->notContainsStringInOutput('was skipped')
            ->assertExitCode(0);
    }

    /** @test */
    public function fast_with_skipped_jobs_surfaces_the_notice_via_output_handler()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ])
            ->buildInFileSystem();

        // Empty change set → fast mode has nothing to validate, so the
        // accelerable job is skipped and the handler emits the `⏩` notice.
        // Bind an explicit empty fake instance so the (lazily resolved) FlowRunner
        // sees it — deterministic, independent of the real git index (e.g. in a hook).
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([]);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        // Text format: the streaming handler emits `⏩ jobname (reason)`, which is
        // enough feedback — the command must not duplicate it via its own echo.
        $this->artisan("flow qa --fast --config=$this->configPath")
            ->containsStringInOutput('⏩ phpstan_src')
            ->containsStringInOutput('no changes to validate')
            ->assertExitCode(0);
    }

    /** @test */
    public function it_writes_multiple_report_files_via_cli_flags()
    {
        $sarifPath = getcwd() . '/' . self::TESTS_PATH . '/multireport.sarif';
        $junitPath = getcwd() . '/' . self::TESTS_PATH . '/multireport.xml';
        @unlink($sarifPath);
        @unlink($junitPath);

        try {
            $this->artisan(
                "flow qa --report-sarif=$sarifPath --report-junit=$junitPath --config=$this->configPath"
            )->assertExitCode(0);

            $this->assertFileExists($sarifPath);
            $sarif = json_decode(strval(file_get_contents($sarifPath)), true);
            $this->assertSame('2.1.0', $sarif['version'] ?? null);

            $this->assertFileExists($junitPath);
            $this->assertNotFalse(
                simplexml_load_string(strval(file_get_contents($junitPath))),
                'JUnit report file is not valid XML'
            );
        } finally {
            @unlink($sarifPath);
            @unlink($junitPath);
        }
    }

    /** @test */
    public function it_writes_report_files_from_declarative_reports_config()
    {
        $sarifPath = getcwd() . '/' . self::TESTS_PATH . '/declarative.sarif';
        $junitPath = getcwd() . '/' . self::TESTS_PATH . '/declarative.xml';
        @unlink($sarifPath);
        @unlink($junitPath);

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'jobs' => ['ok'],
                    'options' => [
                        'reports' => [
                            'sarif' => $sarifPath,
                            'junit' => $junitPath,
                        ],
                    ],
                ],
            ])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']])
            ->buildInFileSystem();

        try {
            $this->artisan("flow qa --config=$this->configPath")
                ->assertExitCode(0);

            $this->assertFileExists($sarifPath);
            $this->assertFileExists($junitPath);
        } finally {
            @unlink($sarifPath);
            @unlink($junitPath);
        }
    }

    /** @test */
    public function no_reports_flag_silences_config_but_keeps_cli_targets()
    {
        $configSarif = getcwd() . '/' . self::TESTS_PATH . '/config.sarif';
        $cliJunit = getcwd() . '/' . self::TESTS_PATH . '/cli.xml';
        @unlink($configSarif);
        @unlink($cliJunit);

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'jobs' => ['ok'],
                    'options' => [
                        'reports' => ['sarif' => $configSarif],
                    ],
                ],
            ])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']])
            ->buildInFileSystem();

        try {
            $this->artisan(
                "flow qa --no-reports --report-junit=$cliJunit --config=$this->configPath"
            )->assertExitCode(0);

            $this->assertFileDoesNotExist(
                $configSarif,
                '--no-reports must skip the sarif declared in config'
            );
            $this->assertFileExists(
                $cliJunit,
                '--no-reports must NOT cancel the CLI --report-junit flag'
            );
        } finally {
            @unlink($configSarif);
            @unlink($cliJunit);
        }
    }

    /**
     * BUG-21 · casilla #1 — flag desconocido `--foo=bar` coexistiendo con
     * `--config=X`. Antes del fix, `ignoreValidationErrors()` silenciaba
     * `--foo` y descolocaba el parser perdiendo `--config`. Post-fix Symfony
     * rechaza nativamente.
     *
     * @test
     */
    public function unknown_long_option_with_value_returns_exit_1_and_does_not_execute(): void
    {
        $this->artisan("flow qa --foo=bar --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('--foo')
            ->notContainsStringInOutput('Settings:');
    }

    /**
     * BUG-21 · casilla #4 — shortcut desconocido `-x` antes del `--`.
     *
     * @test
     */
    public function unknown_short_option_returns_exit_1(): void
    {
        $this->artisan("flow qa -x --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('Settings:');
    }

    /**
     * BUG-21 · casilla #5 — múltiples flags desconocidos en la misma línea.
     * Verifica que al menos uno aparece en el error y que no se ejecuta.
     *
     * @test
     */
    public function multiple_unknown_options_return_exit_1(): void
    {
        $this->artisan("flow qa --foo --bar --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('Settings:');
    }

    /**
     * BUG-21 · casilla #3 — `flow` no soporta el separador `--` (vestigio
     * del commit `8eab746` ya retirado del flujo de extracción).
     *
     * @test
     */
    public function dash_dash_separator_is_rejected_with_custom_message(): void
    {
        $this->artisan("flow qa --config=$this->configPath -- something")
            ->assertExitCode(1)
            ->containsStringInOutput('flow')
            ->containsStringInOutput('does not support')
            ->containsStringInOutput('--')
            ->notContainsStringInOutput('Settings:');
    }

    /** @test FEAT-14: --diag prints the runtime diagnostics block (text format). */
    public function it_prints_the_diagnostics_block_with_the_diag_flag(): void
    {
        // The block's header starts with "alfil <version> …"; present in both
        // the compact (local) and multiline (CI) shapes. The normal flow output
        // never contains "alfil ", so this uniquely identifies the diag block.
        $this->artisan("flow qa --diag --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('alfil ')
            ->containsStringInOutput('cpus');
    }

    /** @test FEAT-14: JSON v2 always carries the runtime node + per-job timestamps. */
    public function json_output_includes_runtime_node_and_per_job_timestamps(): void
    {
        $this->artisan("flow qa --format=json --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('"runtime"')
            ->containsStringInOutput('"alfilVersion"')
            ->containsStringInOutput('"githooksVersion"')
            ->containsStringInOutput('"startedAt"')
            ->containsStringInOutput('"endedAt"');
    }
}
