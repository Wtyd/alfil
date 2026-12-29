<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * FEAT-25 — `flow --repeat` driven through the embedded .phar. Fails against a
 * binary without the feature: `--repeat` is an unknown option there (exit 1,
 * no flap report on stdout).
 *
 * @group release
 */
class RepeatReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $dir = self::TESTS_PATH;
        $writer = "$dir/writer.php";
        // Pass k writes the outcome of `T::t` from the script: g passed, n failed, ! nothing, c a corrupt file,
        // p failed as PHPUnit writes a PDOException.
        file_put_contents($writer, <<<'PHP'
<?php
[, $script, $counter, $out] = $argv;
$pass = is_file($counter) ? (int) file_get_contents($counter) : 0;
file_put_contents($counter, (string) ($pass + 1));
$token = explode(',', $script)[$pass] ?? '!';
if ($token === '!') {
    exit(2);
}
if ($token === 'c') {
    file_put_contents($out, '<testsuites><broken');
    exit(0);
}
$children = [
    'g' => '',
    'n' => '<failure>boom</failure>',
    'p' => "<error type=\"PDOException\">T::t\nPDOException: SQLSTATE[HY000] [2002] Connection refused (attempt $pass)\n\n/app/T.php:3</error>",
];
file_put_contents($out, '<?xml version="1.0"?><testsuites><testsuite name="s">'
    . "<testcase classname=\"T\" name=\"t\">{$children[$token]}</testcase></testsuite></testsuites>");
exit($token === 'g' ? 0 : 1);
PHP);

        $this->configPath = "$dir/githooks.php";
        $this->writeConfig('g,n,g,n');
    }

    private function writeConfig(string $script, bool $twinJob = false): void
    {
        $dir = self::TESTS_PATH;
        $suite = [
            'type'   => 'custom',
            'script' => PHP_BINARY . " $dir/writer.php $script $dir/counter $dir/junit.xml",
            'junit'  => "$dir/junit.xml",
        ];
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('tests', $twinJob ? ['suite', 'twin'] : ['suite'])
            ->setV3Jobs($twinJob ? ['suite' => $suite, 'twin' => $suite] : ['suite' => $suite]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildPhp());
    }

    /** @test */
    public function the_phar_reports_a_test_that_flips_between_passes_as_flaky(): void
    {
        passthru("$this->alfil flow tests --repeat=4 --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'stdout must be the flap report and nothing else');
        $this->assertSame(1, $exitCode);
        $this->assertSame(
            [
                [
                    'job' => 'suite', 'test' => 'T::t', 'class' => 'flaky', 'passed' => 2, 'failed' => 2, 'skipped' => 0, 'absent' => 0,
                    'failures' => [['type' => '', 'message' => 'boom', 'count' => 2]],
                ],
            ],
            $decoded['tests']
        );
    }

    /** @test */
    public function the_phar_never_reads_a_previous_pass_as_the_result_of_a_crashed_one(): void
    {
        $this->writeConfig('g,!');

        passthru("$this->alfil flow tests --repeat=2 --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame(0, $exitCode);
        $this->assertSame([1, [['pass' => 2, 'job' => 'suite', 'reason' => 'missing']]], [
            $decoded['tests'][0]['passed'],
            $decoded['anomalies'],
        ]);
    }


    /**
     * @test
     * @dataProvider flapThresholds
     *
     * The threshold is a count over the rarer outcome: with 2 passes and 2
     * failures the test is flaky at `--flap-threshold=2` and only suspect
     * (listed, exit 0) one step above.
     */
    public function the_flap_threshold_is_a_count_over_the_rarer_outcome(int $threshold, string $class, int $exit): void
    {
        passthru("$this->alfil flow tests --repeat=4 --flap-threshold=$threshold --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame([$exit, $class, $exit === 0], [$exitCode, $decoded['tests'][0]['class'], $decoded['success']]);
    }

    /** @return array<string, array{int, string, int}> */
    public function flapThresholds(): array
    {
        return [
            'rarer outcome == threshold (flaky, fails)'  => [2, 'flaky', 1],
            'rarer outcome < threshold (suspect, passes)' => [3, 'suspect', 0],
        ];
    }

    /** @test Two jobs writing the same junit file cannot be told apart: refused before the first pass. */
    public function two_jobs_writing_the_same_junit_file_are_refused(): void
    {
        $this->writeConfig('g,n', true);

        $output = [];
        exec("$this->alfil flow tests --repeat=2 --config=$this->configPath 2>&1", $output, $exitCode);

        $dir = self::TESTS_PATH;
        $this->assertSame(1, $exitCode);
        $this->assertSame(
            "Jobs 'suite' and 'twin' both write their junit file to '$dir/junit.xml'; --repeat cannot tell their tests apart. Give each job its own 'junit' path.",
            trim(implode("\n", $output))
        );
        $this->assertFileDoesNotExist("$dir/counter", 'no pass may run');
    }

    /**
     * @test
     * @dataProvider singleRunFormats
     */
    public function single_run_formats_are_refused_with_repeat(string $format): void
    {
        $output = [];
        exec("$this->alfil flow tests --repeat=2 --format=$format --config=$this->configPath 2>&1", $output, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            "--format=$format describes a single run and cannot be used with --repeat. Use text or json.",
            trim(implode("\n", $output))
        );
    }

    /** @return array<string, array{string}> */
    public function singleRunFormats(): array
    {
        return ['junit' => ['junit'], 'sarif' => ['sarif'], 'codeclimate' => ['codeclimate']];
    }

    /** @test Flags that describe one run are ignored, and stderr names them. */
    public function single_run_flags_are_ignored_with_a_warning(): void
    {
        $stderr = self::TESTS_PATH . '/stderr.txt';

        exec("$this->alfil flow tests --repeat=2 --save-history --monitor --format=json --config=$this->configPath 2>$stderr", $output, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertSame('Warning: --save-history, --monitor ignored with --repeat.', trim((string) file_get_contents($stderr)));
    }

    /** @test A junit file the pass wrote but cannot be parsed is an anomaly, not a result. */
    public function a_corrupt_junit_file_is_reported_as_an_anomaly(): void
    {
        $this->writeConfig('g,c,g');

        passthru("$this->alfil flow tests --repeat=3 --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame(0, $exitCode);
        $this->assertSame([2, [['pass' => 2, 'job' => 'suite', 'reason' => 'corrupt']]], [
            $decoded['tests'][0]['passed'],
            $decoded['anomalies'],
        ]);
    }

    /** @test --dry-run shows the plan once and repeats nothing. */
    public function dry_run_shows_the_plan_once_and_runs_no_pass(): void
    {
        passthru("$this->alfil flow tests --repeat=3 --dry-run --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertSame(0, $exitCode);
        $this->assertSame(true, $decoded['dryRun']);
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/counter', 'the script must not have run');
    }

    /**
     * @test
     *
     * `--keep-junit` keeps what each pass wrote; without it only the last
     * pass's file survives. A pass that wrote nothing leaves no file, and the
     * files an earlier run left for the job are gone. Against a binary
     * without the option it is unknown: exit 1 and no pass runs.
     */
    public function keep_junit_keeps_the_file_of_every_pass_and_drops_an_earlier_run(): void
    {
        $this->writeConfig('g,n,!');
        $kept = self::TESTS_PATH . '/kept';
        mkdir($kept);
        file_put_contents("$kept/suite.pass-7.xml", 'earlier run');
        file_put_contents("$kept/notes.txt", 'mine');

        passthru("$this->alfil flow tests --repeat=3 --keep-junit=$kept --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'stdout must be the flap report and nothing else');
        $this->assertSame([1, 'flaky'], [$exitCode, $decoded['tests'][0]['class']]);
        $this->assertSame(
            ['notes.txt', 'suite.pass-1.xml', 'suite.pass-2.xml'],
            array_values(array_diff(scandir($kept) ?: [], ['.', '..']))
        );
        $this->assertStringNotContainsString('<failure>', (string) file_get_contents("$kept/suite.pass-1.xml"));
        $this->assertStringContainsString('<failure>boom</failure>', (string) file_get_contents("$kept/suite.pass-2.xml"));
    }

    /**
     * @test
     *
     * Each test says why it failed: the type of the exception and its message,
     * read the way PHPUnit writes them, with the passes that differ only in a
     * number counted as one failure. A binary without it has no `failures`.
     */
    public function the_phar_reports_why_a_test_failed_grouped_across_passes(): void
    {
        $this->writeConfig('p,g,p,n');

        passthru("$this->alfil flow tests --repeat=4 --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'stdout must be the flap report and nothing else');
        $this->assertSame(1, $exitCode);
        $this->assertSame(
            [
                ['type' => 'PDOException', 'message' => 'SQLSTATE[HY000] [2002] Connection refused (attempt 0)', 'count' => 2],
                ['type' => '', 'message' => 'boom', 'count' => 1],
            ],
            $decoded['tests'][0]['failures'] ?? null
        );
    }

    /** @test The text report lists them under the test, the class without its namespace. */
    public function the_text_report_of_the_phar_lists_the_failures_under_the_test(): void
    {
        $this->writeConfig('p,g');

        passthru("$this->alfil flow tests --repeat=2 --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "T::t  (suite)\n            1x PDOException: SQLSTATE[HY000] [2002] Connection refused (attempt 0)",
            $this->getActualOutput()
        );
    }

    // ── --keep-junit as the binary answers it (tests/System/Release/factors-4.1.md) ──

    /**
     * @test
     * @dataProvider singleRuns
     *
     * Without a repeated run there is nothing to keep: the option is named on
     * stderr, the flow runs once and the directory is never created.
     */
    public function keep_junit_without_a_repeated_run_warns_and_creates_nothing(string $flags): void
    {
        $kept = self::TESTS_PATH . '/kept';
        $stderr = self::TESTS_PATH . '/stderr.txt';

        exec("$this->alfil flow tests $flags --keep-junit=$kept --format=json --config=$this->configPath 2>$stderr", $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString(
            '--keep-junit has no effect without --repeat=N (N >= 2). Ignoring.',
            (string) file_get_contents($stderr)
        );
        $this->assertSame('1', file_get_contents(self::TESTS_PATH . '/counter'), 'the flow runs once');
        $this->assertDirectoryDoesNotExist($kept);
    }

    /**
     * @return array<string, array{string}>
     */
    public function singleRuns(): array
    {
        return [
            'no --repeat' => [''],
            '--repeat=1'  => ['--repeat=1'],
        ];
    }

    /** @test A dry run repeats nothing, so it keeps nothing and says nothing about it. */
    public function a_dry_run_ignores_keep_junit(): void
    {
        $kept = self::TESTS_PATH . '/kept';

        passthru("$this->alfil flow tests --repeat=3 --dry-run --keep-junit=$kept --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('--keep-junit', $this->getActualOutput());
        $this->assertDirectoryDoesNotExist($kept);
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/counter', 'the script must not have run');
    }

    /**
     * @test
     * @dataProvider unusableDirectories
     *
     * A directory that cannot be used is found out before the first pass:
     * exit 1, the reason on screen, and the suite never starts.
     */
    public function keep_junit_with_a_directory_it_cannot_use_runs_no_pass(string $suffix, string $message): void
    {
        $dir = (string) realpath(self::TESTS_PATH . '/writer.php') . $suffix;

        passthru("$this->alfil flow tests --repeat=2 --keep-junit=$dir --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(sprintf($message, $dir), $this->getActualOutput());
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/counter', 'no pass may run');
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

    /** @test Two jobs whose names become the same file name would overwrite each other's passes. */
    public function keep_junit_refuses_two_jobs_that_would_share_a_file_name(): void
    {
        $dir = self::TESTS_PATH;
        $job = static function (string $name) use ($dir): array {
            return [
                'type'   => 'custom',
                'script' => PHP_BINARY . " $dir/writer.php g,g $dir/counter_$name $dir/$name.xml",
                'junit'  => "$dir/$name.xml",
            ];
        };
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('tests', ['api/tests', 'api-tests'])
            ->setV3Jobs(['api/tests' => $job('a'), 'api-tests' => $job('b')]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildPhp());

        passthru("$this->alfil flow tests --repeat=2 --keep-junit=$dir/kept --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "--keep-junit: jobs 'api/tests' and 'api-tests' would both be kept as 'api-tests.pass-N.xml'. Rename one of them.",
            $this->getActualOutput()
        );
        $this->assertFileDoesNotExist("$dir/counter_a", 'no pass may run');
        $this->assertDirectoryDoesNotExist("$dir/kept");
    }

    /**
     * @test
     *
     * Keeping the files changes neither the report nor the exit code: the
     * same four passes — passed, failed, a file that does not parse, nothing
     * written — give the same document with and without the option. The
     * directory is created with its parents, and the file that does not parse
     * is kept as it was written.
     */
    public function keep_junit_changes_neither_the_report_nor_the_exit_code(): void
    {
        $this->writeConfig('g,n,c,!');
        $kept = self::TESTS_PATH . '/reports/kept/passes';
        $command = "$this->alfil flow tests --repeat=4 --format=json --config=$this->configPath";

        exec("$command 2>/dev/null", $plain, $plainExit);
        unlink(self::TESTS_PATH . '/counter');
        exec("$command --keep-junit=$kept 2>/dev/null", $keeping, $keepingExit);

        $this->assertIsArray(json_decode(implode("\n", $plain), true), 'stdout must be the flap report and nothing else');
        $this->assertSame(
            [$plainExit, json_decode(implode("\n", $plain), true)],
            [$keepingExit, json_decode(implode("\n", $keeping), true)]
        );
        $this->assertSame(
            ['suite.pass-1.xml', 'suite.pass-2.xml', 'suite.pass-3.xml'],
            array_values(array_diff(scandir($kept) ?: [], ['.', '..']))
        );
        $this->assertSame('<testsuites><broken', file_get_contents("$kept/suite.pass-3.xml"));
    }
}
