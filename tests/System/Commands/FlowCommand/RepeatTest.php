<?php

declare(strict_types=1);

namespace Tests\System\Commands\FlowCommand;

use Tests\Doubles\ClockedFlowExecutor;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Output\OutputHandler;

/**
 * `flow --repeat` end to end (FEAT-25): table B of tests/Unit/Flaky/factors.md
 * plus the pathogenic class of the invariant — a pass that writes no junit
 * file while the previous pass's file is still on disk.
 *
 * Each `suite*` job runs a small PHP writer that reads a counter and writes
 * the outcome of the test `T::t` for that pass from a comma-separated script:
 *   g = passed, n = failed, c = writes a file that is not XML,
 *   ! = writes nothing (a crashed run), h = hangs before writing anything,
 *   p = failed as PHPUnit writes a PDOException, a = as it writes an assertion
 *   whose message carries the number of the pass.
 */
class RepeatTest extends SystemTestCase
{
    private string $configPath;

    private string $reportPath;

    private string $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->reportPath = getcwd() . '/' . self::TESTS_PATH . '/flap.json';
        $this->writer = getcwd() . '/' . self::TESTS_PATH . '/writer.php';

        file_put_contents($this->writer, <<<'PHP'
<?php
[, $script, $counter, $out] = $argv;
$pass = is_file($counter) ? (int) file_get_contents($counter) : 0;
file_put_contents($counter, (string) ($pass + 1));
$token = explode(',', $script)[$pass] ?? '!';
if ($token === '!') {
    exit(2);
}
if ($token === 'h') {
    file_put_contents(__DIR__ . '/hung', '[' . basename($counter) . ' ' . ($pass + 1) . ']', FILE_APPEND);
    sleep(5);
    $token = 'g';
}
if ($token === 'c') {
    file_put_contents($out, '<testsuites><unclosed');
    exit(1);
}
$children = [
    'g' => '',
    'n' => '<failure>boom</failure>',
    'p' => "<error type=\"PDOException\">T::t\nPDOException: SQLSTATE[HY000] [2002] Connection refused\n\n/app/T.php:3</error>",
    'a' => '<failure type="PHPUnit\Framework\ExpectationFailedException">T::t' . "\nFailed asserting that " . ($pass + 1)
        . " is identical to 1.\n\n/app/T.php:5</failure>",
];
file_put_contents($out, '<?xml version="1.0"?><testsuites><testsuite name="s">'
    . "<testcase classname=\"T\" name=\"t\">{$children[$token]}</testcase></testsuite></testsuites>");
exit($token === 'g' ? 0 : 1);
PHP);
    }

    /**
     * A custom job that writes `T::t` following $script into its junit file.
     *
     * @return array<string, mixed>
     */
    private function suiteJob(string $script, string $junit = 'junit.xml', string $counter = 'counter'): array
    {
        $dir = self::TESTS_PATH;

        return [
            'type'   => 'custom',
            'script' => PHP_BINARY . " -n $this->writer $script $dir/$counter $dir/$junit",
            // Relative on purpose: resolved against the working directory.
            'junit'  => "$dir/$junit",
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $jobs
     * @param array<string, mixed> $flow its options, or its jobs when they are not just the names
     */
    private function writeConfig(array $jobs, array $flow = []): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Flows(['tests' => $flow + ['jobs' => array_keys($jobs)]])
            ->setV3Jobs($jobs)
            ->buildInFileSystem();
    }

    /**
     * @return array<string, mixed>
     */
    private function flapReport(): array
    {
        $decoded = json_decode((string) file_get_contents($this->reportPath), true);
        $this->assertIsArray($decoded, 'the flap report must be one JSON document');

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function testRow(string $test = 'T::t'): array
    {
        foreach ($this->flapReport()['tests'] as $row) {
            if ($row['test'] === $test) {
                return $row;
            }
        }
        $this->fail("No row for $test in the flap report");
    }

    /**
     * The report in one line a test (passed/failed), a job
     * (passed/failed/skipped) and a pass left out.
     *
     * @return array<string, string[]>
     */
    private function reportInBrief(): array
    {
        $report = $this->flapReport();

        return [
            'tests'        => array_map(static fn(array $row): string => "{$row['job']}: {$row['class']} {$row['passed']}/{$row['failed']}", $report['tests']),
            'jobs'         => array_map(static fn(array $row): string => "{$row['name']}: {$row['passed']}/{$row['failed']}/{$row['skipped']}", $report['jobs']),
            'left out'     => array_map(static fn(array $row): string => "{$row['job']}: pass {$row['pass']}, {$row['reason']}", $report['anomalies']),
            'inconclusive' => $report['inconclusiveJobs'],
        ];
    }

    private function passesRun(string $counter = 'counter'): int
    {
        $path = self::TESTS_PATH . "/$counter";

        return is_file($path) ? (int) file_get_contents($path) : 0;
    }

    /**
     * @return string[] sorted names of what a directory under the tests path holds
     */
    private function entries(string $dir): array
    {
        return array_values(array_diff(scandir(self::TESTS_PATH . "/$dir") ?: [], ['.', '..']));
    }

    private static function junit(string $child = ''): string
    {
        return '<?xml version="1.0"?><testsuites><testsuite name="s">'
            . "<testcase classname=\"T\" name=\"t\">$child</testcase></testsuite></testsuites>";
    }

    // ── Table B: when the repeated run happens at all ─────────────────────

    /**
     * @test
     * @dataProvider singleRunInvocations
     */
    public function without_a_repeat_of_two_or_more_the_flow_runs_once(string $flags): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);

        $this->artisan("flow tests $flags --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('Flaky test report');

        $this->assertSame(1, $this->passesRun());
    }

    /**
     * @return array<string, array{string}>
     */
    public function singleRunInvocations(): array
    {
        return [
            'no --repeat'  => [''],
            '--repeat=1'   => ['--repeat=1'],
        ];
    }

    /** @test */
    public function a_dry_run_ignores_repeat_and_runs_nothing(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);

        $this->artisan("flow tests --repeat=3 --dry-run --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('Flaky test report');

        $this->assertSame(0, $this->passesRun());
    }

    /**
     * @test
     * @dataProvider invalidCounts
     */
    public function a_count_that_is_not_a_positive_integer_is_refused_before_running(string $flag, string $value): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);

        $this->artisan("flow tests --$flag=$value --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("--$flag expects a positive integer; got '$value'.");

        $this->assertSame(0, $this->passesRun());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function invalidCounts(): array
    {
        return [
            'repeat zero'            => ['repeat', '0'],
            'repeat negative'        => ['repeat', '-2'],
            'repeat not a number'    => ['repeat', 'many'],
            'repeat decimal'         => ['repeat', '1.5'],
            'threshold zero'         => ['flap-threshold', '0'],
            'threshold not a number' => ['flap-threshold', 'x'],
        ];
    }

    /** @test */
    public function a_threshold_without_repeat_warns_and_runs_once(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);

        $this->artisan("flow tests --flap-threshold=2 --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('--flap-threshold has no effect without --repeat=N (N >= 2). Ignoring.');

        $this->assertSame(1, $this->passesRun());
    }

    /**
     * @test
     * @dataProvider singleRunFormats
     */
    public function a_format_that_describes_one_run_is_refused(string $format): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);

        $this->artisan("flow tests --repeat=2 --format=$format --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("--format=$format describes a single run and cannot be used with --repeat. Use text or json.");

        $this->assertSame(0, $this->passesRun());
    }

    /**
     * @return array<string, array{string}>
     */
    public function singleRunFormats(): array
    {
        return [
            'junit'       => ['junit'],
            'sarif'       => ['sarif'],
            'codeclimate' => ['codeclimate'],
            'agent-hook'  => ['agent-hook'],
            'claude-code' => ['claude-code'],
        ];
    }

    /** @test */
    public function an_unknown_format_falls_back_to_the_text_report(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g')]);

        $this->artisan("flow tests --repeat=2 --format=csv --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("Unknown format 'csv'. Using text output.")
            ->containsStringInOutput("Flaky test report: flow 'tests', 2 passes, flap threshold 1");
    }

    /** @test */
    public function a_flow_without_any_junit_file_is_refused(): void
    {
        $this->writeConfig(['lint' => ['type' => 'custom', 'script' => 'true']]);

        $this->artisan("flow tests --repeat=2 --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput(
                "--repeat needs at least one job in flow 'tests' that declares 'junit' (or 'log-junit' on phpunit and paratest jobs)."
            );
    }

    /** @test */
    public function two_jobs_writing_the_same_junit_file_are_refused(): void
    {
        $this->writeConfig([
            'suite_a' => $this->suiteJob('g,g', 'shared.xml', 'counter_a'),
            'suite_b' => $this->suiteJob('g,g', 'shared.xml', 'counter_b'),
        ]);

        $shared = self::TESTS_PATH . '/shared.xml';
        $this->artisan("flow tests --repeat=2 --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput(
                "Jobs 'suite_a' and 'suite_b' both write their junit file to '$shared'; "
                . "--repeat cannot tell their tests apart. Give each job its own 'junit' path."
            );

        $this->assertSame([0, 0], [$this->passesRun('counter_a'), $this->passesRun('counter_b')]);
    }

    // ── What a repeated run reports ──────────────────────────────────────

    /** @test */
    public function it_runs_every_pass_even_when_they_fail(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('n,n,n,n')]);

        $this->artisan("flow tests --repeat=4 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame(4, $this->passesRun());
    }

    /** @test */
    public function a_test_that_both_passes_and_fails_is_flaky_and_fails_the_command(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,n,g,n')]);

        $this->artisan("flow tests --repeat=4 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame(
            [
                'job' => 'suite', 'test' => 'T::t', 'class' => 'flaky', 'passed' => 2, 'failed' => 2, 'skipped' => 0, 'absent' => 0,
                'failures' => [['type' => '', 'message' => 'boom', 'count' => 2]],
            ],
            $this->testRow()
        );
    }

    /** @test */
    public function below_the_threshold_a_flaky_test_is_suspect_and_the_command_passes(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g,n')]);

        $this->artisan("flow tests --repeat=4 --flap-threshold=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame(['suspect', 2], [$this->testRow()['class'], $this->flapReport()['threshold']]);
    }

    /**
     * The pathogenic class: the pass that crashes finds the previous pass's
     * junit file on disk. Without clearing it first, `T::t` would read as
     * passed twice.
     *
     * @test
     */
    public function a_pass_that_writes_no_junit_never_reads_the_previous_one(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,!')]);

        $this->artisan("flow tests --repeat=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame([1, 0], [$this->testRow()['passed'], $this->testRow()['failed']]);
        $this->assertSame([['pass' => 2, 'job' => 'suite', 'reason' => 'missing']], $this->flapReport()['anomalies']);
    }

    /** @test */
    public function a_junit_file_left_by_an_earlier_run_is_not_read_as_a_result(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('!,!')]);
        file_put_contents(
            self::TESTS_PATH . '/junit.xml',
            '<?xml version="1.0"?><testsuites><testsuite name="s"><testcase classname="T" name="t"/></testsuite></testsuites>'
        );

        $this->artisan("flow tests --repeat=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame([[], ['suite']], [$this->flapReport()['tests'], $this->flapReport()['inconclusiveJobs']]);
    }

    /** @test */
    public function a_job_without_junit_is_counted_per_pass(): void
    {
        $this->writeConfig([
            'suite' => $this->suiteJob('g,g,g'),
            'lint'  => ['type' => 'custom', 'script' => 'false'],
        ]);

        $this->artisan("flow tests --repeat=3 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame(
            ['name' => 'lint', 'junit' => null, 'passed' => 0, 'failed' => 3, 'skipped' => 0, 'readablePasses' => 0],
            $this->flapReport()['jobs'][1]
        );
    }

    /** @test */
    public function the_text_report_logs_each_pass_and_lists_the_flaky_test(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,n')]);

        $this->artisan("flow tests --repeat=2 --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('Pass 1/2: jobs 1 passed, 0 failed, 0 skipped')
            ->containsStringInOutput('Pass 2/2: jobs 0 passed, 1 failed, 0 skipped')
            ->containsStringInOutput('  FLAKY     1/2  passed  T::t  (suite)');
    }

    /** @test */
    public function options_that_describe_a_single_run_are_reported_as_ignored(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g')]);

        $this->artisan("flow tests --repeat=2 --save-history --monitor --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('Warning: --save-history, --monitor ignored with --repeat.');
    }

    /**
     * Neither what the flags ask for nor what the configuration does. The same
     * command without `--repeat` writes all of it.
     *
     * @test
     */
    public function a_repeated_run_writes_neither_history_nor_report_files(): void
    {
        $reports = self::TESTS_PATH . '/reports';
        mkdir($reports);
        $options = ['history-size' => 5, 'reports' => ['junit' => "$reports/configured.xml"]];
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')], ['options' => $options]);
        $command = "flow tests --save-history --report-json=$reports/asked-for.json --config=$this->configPath";

        $this->artisan("$command --repeat=2")->assertExitCode(0);
        $this->assertSame([[], false], [$this->entries('reports'), is_dir(self::TESTS_PATH . '/.alfil')]);

        $this->artisan($command)->assertExitCode(0);
        $this->assertSame(
            [['asked-for.json', 'configured.xml'], true],
            [$this->entries('reports'), is_dir(self::TESTS_PATH . '/.alfil/history')]
        );
    }

    // ── Table F: the options of the flow, pass by pass ───────────────────

    /**
     * `prepare` has no junit and runs before the tests. When it fails they do
     * not run: whatever stopped them, that pass leaves their counts and the
     * next one starts afresh.
     *
     * @test
     * @dataProvider passesWithoutTests
     *
     * @param array<string, string[]> $brief
     */
    public function a_pass_in_which_the_tests_do_not_run_is_left_out(
        string $stopper,
        string $prepare,
        int $exitCode,
        int $ran,
        array $brief
    ): void {
        $before = $this->suiteJob($prepare, 'prepare.xml', 'prepared');
        unset($before['junit']);
        $needs = $stopper === 'needs';
        $this->writeConfig(
            ['prepare' => $before, 'suite' => $this->suiteJob('g,g,g')],
            $needs ? ['jobs' => ['prepare', ['job' => 'suite', 'needs' => ['prepare']]]] : []
        );
        $flag = $needs ? '' : $stopper;

        $this->artisan("flow tests --repeat=3 $flag --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode($exitCode);

        $this->assertSame([3, $ran], [$this->passesRun('prepared'), $this->passesRun()]);
        $this->assertSame($brief, $this->reportInBrief());
    }

    /**
     * @return array<string, array{string, string, int, int, array<string, string[]>}>
     */
    public function passesWithoutTests(): array
    {
        $rows = [];
        foreach (['needs', '--fail-fast'] as $stopper) {
            $rows["$stopper, prepare never fails"] = [$stopper, 'g,g,g', 0, 3, [
                'tests'        => ['suite: stable-pass 3/0'],
                'jobs'         => ['prepare: 3/0/0', 'suite: 3/0/0'],
                'left out'     => [],
                'inconclusive' => [],
            ]
            ];
            $rows["$stopper, prepare fails in the first pass"] = [$stopper, 'n,g,g', 0, 2, [
                'tests'        => ['suite: stable-pass 2/0'],
                'jobs'         => ['prepare: 2/1/0', 'suite: 2/0/1'],
                'left out'     => ['suite: pass 1, missing'],
                'inconclusive' => [],
            ]
            ];
            $rows["$stopper, prepare fails in every pass"] = [$stopper, 'n,n,n', 1, 0, [
                'tests'        => [],
                'jobs'         => ['prepare: 0/3/0', 'suite: 0/0/3'],
                'left out'     => ['suite: pass 1, missing', 'suite: pass 2, missing', 'suite: pass 3, missing'],
                'inconclusive' => ['suite'],
            ]
            ];
        }

        return $rows;
    }

    /**
     * A job killed by its `timeout` writes no junit either. Both cases share
     * the run, since a pass that hangs costs a second.
     *
     * @test
     * @group slow
     */
    public function a_pass_killed_by_the_timeout_of_its_job_is_left_out(): void
    {
        // The clock moves in the passes in which a job hangs, once it has: two
        // seconds for `always`, and a hundred more for `once`. With a longer
        // timeout, `once` has time to end in the pass in which only the other hangs.
        $hung = getcwd() . '/' . self::TESTS_PATH . '/hung';
        file_put_contents($hung, '');
        $this->app->instance(FlowExecutor::class, new ClockedFlowExecutor(static function (int $pass) use ($hung): float {
            $jobs = (string) file_get_contents($hung);
            if (strpos($jobs, "[counter_always $pass]") === false) {
                return 0.0;
            }
            return strpos($jobs, "[counter_once $pass]") === false ? 2.0 : 102.0;
        }));
        $this->writeConfig([
            'once'   => ['timeout' => 100] + $this->suiteJob('h,g', 'once.xml', 'counter_once'),
            'always' => ['timeout' => 1] + $this->suiteJob('h,h', 'always.xml', 'counter_always'),
        ], ['options' => ['processes' => 2]]);

        $this->artisan("flow tests --repeat=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame([2, 2], [$this->passesRun('counter_once'), $this->passesRun('counter_always')]);
        $this->assertSame(
            [
                'tests'        => ['once: stable-pass 1/0'],
                'jobs'         => ['once: 1/1/0', 'always: 0/2/0'],
                'left out'     => ['once: pass 1, missing', 'always: pass 1, missing', 'always: pass 2, missing'],
                'inconclusive' => ['always'],
            ],
            $this->reportInBrief()
        );
    }

    /**
     * A repeated run answers for its tests, not for its time. The budget adds
     * up the time of every job, so four of half a second at once exceed one
     * second without taking it; without `--repeat` the flow fails for that.
     * The clock moves that half second once the jobs are running.
     *
     * @test
     */
    public function an_exceeded_time_budget_does_not_fail_a_repeated_run(): void
    {
        $readings = 0;
        $this->app->instance(FlowExecutor::class, new ClockedFlowExecutor(static function () use (&$readings): float {
            return $readings++ === 0 ? 0.0 : 0.5;
        }, $this->app->make(OutputHandler::class)));
        $jobs = ['suite' => $this->suiteJob('g,g,g')];
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $jobs[$name] = ['type' => 'custom', 'script' => 'true'];
        }
        $this->writeConfig($jobs, ['options' => ['processes' => 5, 'time-budget' => ['fail-after' => 1]]]);

        $this->artisan("flow tests --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('time-budget exceeded');
        $this->artisan("flow tests --repeat=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(0);

        $report = $this->reportInBrief();
        // In the order in which they ended.
        sort($report['jobs']);
        $this->assertSame(
            [
                'tests'        => ['suite: stable-pass 2/0'],
                'jobs'         => ['a: 2/0/0', 'b: 2/0/0', 'c: 2/0/0', 'd: 2/0/0', 'suite: 2/0/0'],
                'left out'     => [],
                'inconclusive' => [],
            ],
            $report
        );
    }

    // ── Table E: why a test failed ───────────────────────────────────────

    /**
     * End to end: the type and the message as PHPUnit writes them, grouped
     * across the passes. The assertion carries the number of its pass, so its
     * two passes are one failure, shown with the message of the first.
     *
     * @test
     */
    public function the_report_says_why_a_test_failed_grouped_across_passes(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('p,a,p,a,g')]);

        $this->artisan("flow tests --repeat=5 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame(
            [
                ['type' => 'PDOException', 'message' => 'SQLSTATE[HY000] [2002] Connection refused', 'count' => 2],
                ['type' => 'PHPUnit\\Framework\\ExpectationFailedException', 'message' => 'Failed asserting that 2 is identical to 1.', 'count' => 2],
            ],
            $this->testRow()['failures']
        );
    }

    /** @test */
    public function the_text_report_lists_the_failures_under_the_test(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('p,p,a,g')]);

        $this->artisan("flow tests --repeat=4 --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput(
                "  FLAKY     1/4  passed  T::t  (suite)\n"
                . "            2x PDOException: SQLSTATE[HY000] [2002] Connection refused\n"
                . '            1x ExpectationFailedException: Failed asserting that 3 is identical to 1.'
            );
    }

    /** @test */
    public function a_test_that_never_failed_carries_an_empty_list_of_failures(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g')]);

        $this->artisan("flow tests --repeat=2 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame([], $this->testRow()['failures']);
    }

    /**
     * I2: `failures` is added and nothing else moves. The whole payload of a
     * run with every kind of row — a flaky test, a corrupt and a missing
     * pass, a job without junit that fails — is the one it was before.
     *
     * @test
     */
    public function failures_is_the_only_thing_added_to_the_payload(): void
    {
        $this->writeConfig([
            'suite' => $this->suiteJob('g,n,c,!'),
            'lint'  => ['type' => 'custom', 'script' => 'false'],
        ]);

        $this->artisan("flow tests --repeat=4 --format=json --output=$this->reportPath --config=$this->configPath")
            ->assertExitCode(1);

        $payload = $this->flapReport();
        $failures = array_column($payload['tests'], 'failures');
        foreach (array_keys($payload['tests']) as $index) {
            unset($payload['tests'][$index]['failures']);
        }

        $this->assertSame([[['type' => '', 'message' => 'boom', 'count' => 1]]], $failures);
        $this->assertSame(
            [
                'version'          => 1,
                'flow'             => 'tests',
                'repeat'           => 4,
                'threshold'        => 1,
                'success'          => false,
                'summary'          => ['stable' => 0, 'flaky' => 1, 'suspect' => 0, 'failing' => 0, 'alwaysSkipped' => 0],
                'tests'            => [
                    ['job' => 'suite', 'test' => 'T::t', 'class' => 'flaky', 'passed' => 1, 'failed' => 1, 'skipped' => 0, 'absent' => 0],
                ],
                'jobs'             => [
                    ['name' => 'suite', 'junit' => self::TESTS_PATH . '/junit.xml', 'passed' => 1, 'failed' => 3, 'skipped' => 0, 'readablePasses' => 2],
                    ['name' => 'lint', 'junit' => null, 'passed' => 0, 'failed' => 4, 'skipped' => 0, 'readablePasses' => 0],
                ],
                'anomalies'        => [
                    ['pass' => 3, 'job' => 'suite', 'reason' => 'corrupt'],
                    ['pass' => 4, 'job' => 'suite', 'reason' => 'missing'],
                ],
                'collisions'       => [],
                'inconclusiveJobs' => [],
            ],
            $payload
        );
    }

    // ── Table D: --keep-junit ────────────────────────────────────────────

    /**
     * K4 end to end: what each pass wrote is kept, byte for byte, under the
     * job's name; a pass that wrote nothing leaves no file, and a job without
     * a junit file never has one. The directory is relative on purpose.
     *
     * @test
     */
    public function keep_junit_keeps_the_file_each_pass_wrote(): void
    {
        $this->writeConfig([
            'suite' => $this->suiteJob('g,n,c,!'),
            'lint'  => ['type' => 'custom', 'script' => 'true'],
        ]);
        $kept = self::TESTS_PATH . '/kept/passes';

        $this->artisan("flow tests --repeat=4 --keep-junit=$kept --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame(['suite.pass-1.xml', 'suite.pass-2.xml', 'suite.pass-3.xml'], $this->entries('kept/passes'));
        $this->assertSame(
            [self::junit(), self::junit('<failure>boom</failure>'), '<testsuites><unclosed'],
            [
                file_get_contents("$kept/suite.pass-1.xml"),
                file_get_contents("$kept/suite.pass-2.xml"),
                file_get_contents("$kept/suite.pass-3.xml"),
            ]
        );
    }

    /**
     * I1: keeping the files changes neither the report nor the exit code.
     * Every kind of row the report can carry is in the fixture — a flaky
     * test, a stable one, a corrupt and a missing pass, a job without junit
     * that fails — and the whole payload is compared. That takes two runs of four
     * passes, which start 16 PHP processes: half a second.
     *
     * @test
     */
    public function keep_junit_changes_neither_the_report_nor_the_exit_code(): void
    {
        $this->writeConfig([
            'suite_a' => $this->suiteJob('g,n,c,!', 'a.xml', 'counter_a'),
            'suite_b' => $this->suiteJob('g,g,g,g', 'b.xml', 'counter_b'),
            'lint'    => ['type' => 'custom', 'script' => 'false'],
        ]);
        $command = "flow tests --repeat=4 --format=json --output=$this->reportPath --config=$this->configPath";

        $plainExit = $this->artisan($command)->run();
        $plain = $this->flapReport();
        unlink($this->reportPath);
        unlink(self::TESTS_PATH . '/counter_a');
        unlink(self::TESTS_PATH . '/counter_b');

        $keptExit = $this->artisan($command . ' --keep-junit=' . self::TESTS_PATH . '/kept')->run();

        $this->assertSame([$plainExit, $plain], [$keptExit, $this->flapReport()]);
        $this->assertSame(
            [
                'suite_a.pass-1.xml',
                'suite_a.pass-2.xml',
                'suite_a.pass-3.xml',
                'suite_b.pass-1.xml',
                'suite_b.pass-2.xml',
                'suite_b.pass-3.xml',
                'suite_b.pass-4.xml',
            ],
            $this->entries('kept')
        );
    }

    /**
     * The pathogenic class: an earlier run with more passes left its files.
     * They are removed before the first pass; what is not a pass of a job of
     * this run stays.
     *
     * @test
     */
    public function keep_junit_removes_the_passes_an_earlier_run_left(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g')]);
        $kept = self::TESTS_PATH . '/kept';
        mkdir($kept);
        foreach (['suite.pass-1.xml', 'suite.pass-2.xml', 'suite.pass-3.xml', 'suite.pass-7.xml', 'other.pass-1.xml', 'notes.txt'] as $file) {
            file_put_contents("$kept/$file", 'earlier run');
        }

        $this->artisan("flow tests --repeat=2 --keep-junit=$kept --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertSame(['notes.txt', 'other.pass-1.xml', 'suite.pass-1.xml', 'suite.pass-2.xml'], $this->entries('kept'));
        $this->assertSame(
            [self::junit(), self::junit(), 'earlier run', 'earlier run'],
            array_map(static fn(string $file): string => (string) file_get_contents("$kept/$file"), [
                'suite.pass-1.xml', 'suite.pass-2.xml', 'other.pass-1.xml', 'notes.txt',
            ])
        );
    }

    /**
     * @test
     * @dataProvider singleRunInvocations
     */
    public function keep_junit_without_a_repeat_of_two_or_more_warns_and_creates_nothing(string $flags): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);
        $kept = self::TESTS_PATH . '/kept';

        $this->artisan("flow tests $flags --keep-junit=$kept --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('--keep-junit has no effect without --repeat=N (N >= 2). Ignoring.');

        $this->assertSame(1, $this->passesRun());
        $this->assertDirectoryDoesNotExist($kept);
    }

    /** @test */
    public function a_dry_run_ignores_keep_junit_and_creates_nothing(): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g,g')]);
        $kept = self::TESTS_PATH . '/kept';

        $this->artisan("flow tests --repeat=3 --dry-run --keep-junit=$kept --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('--keep-junit');

        $this->assertSame(0, $this->passesRun());
        $this->assertDirectoryDoesNotExist($kept);
    }

    /**
     * I3: a directory that cannot be used is found out before the first pass.
     *
     * @test
     * @dataProvider unusableDirectories
     */
    public function keep_junit_with_a_directory_it_cannot_use_runs_no_pass(string $suffix, string $message): void
    {
        $this->writeConfig(['suite' => $this->suiteJob('g,g')]);
        $dir = $this->writer . $suffix;

        $this->artisan("flow tests --repeat=2 --keep-junit=$dir --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput(sprintf($message, $dir));

        $this->assertSame(0, $this->passesRun());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function unusableDirectories(): array
    {
        return [
            'a regular file'       => ['', "--keep-junit: '%s' is not a directory."],
            'below a regular file' => ['/kept', "--keep-junit: cannot create directory '%s'."],
        ];
    }

    /** @test */
    public function keep_junit_refuses_two_jobs_that_would_share_a_file_name(): void
    {
        $this->writeConfig([
            'api/tests' => $this->suiteJob('g,g', 'a.xml', 'counter_a'),
            'api-tests' => $this->suiteJob('g,g', 'b.xml', 'counter_b'),
        ]);
        $kept = self::TESTS_PATH . '/kept';

        $this->artisan("flow tests --repeat=2 --keep-junit=$kept --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput(
                "--keep-junit: jobs 'api/tests' and 'api-tests' would both be kept as 'api-tests.pass-N.xml'. Rename one of them."
            );

        $this->assertSame([0, 0], [$this->passesRun('counter_a'), $this->passesRun('counter_b')]);
        $this->assertDirectoryDoesNotExist($kept);
    }

    /**
     * A copy that fails half way — here a job takes the write permission away
     * from the directory — is said on stderr and changes nothing else: every
     * pass still runs and the report decides the exit code.
     *
     * @test
     */
    public function a_copy_that_fails_during_the_run_warns_and_leaves_the_report_alone(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            $this->markTestSkipped('A read-only directory stops neither Windows nor root.');
        }
        $kept = self::TESTS_PATH . '/kept';
        $this->writeConfig([
            'lock'  => ['type' => 'custom', 'script' => "chmod 0555 $kept"],
            'suite' => $this->suiteJob('g,g'),
        ]);

        try {
            $this->artisan("flow tests --repeat=2 --keep-junit=$kept --config=$this->configPath")
                ->assertExitCode(0)
                ->containsStringInOutput("Warning: --keep-junit could not copy the junit file of job 'suite' for pass 1.")
                ->containsStringInOutput("Warning: --keep-junit could not copy the junit file of job 'suite' for pass 2.")
                ->containsStringInOutput('Summary: 1 stable, 0 flaky, 0 suspect, 0 failing, 0 always skipped.');

            $this->assertSame([2, []], [$this->passesRun(), $this->entries('kept')]);
        } finally {
            chmod($kept, 0755);
        }
    }
}
