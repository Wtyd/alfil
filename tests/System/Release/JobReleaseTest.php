<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * @group release
 */
class JobReleaseTest extends ReleaseTestCase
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

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /** @test */
    public function it_executes_single_job()
    {
        passthru("$this->alfil job phpcs_src --config=$this->configPath", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('passed', $this->getActualOutput());
    }

    /** @test */
    public function it_shows_command_in_dry_run()
    {
        passthru("$this->alfil job phpcs_src --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        // The dry-run renderer indents the command with 5 leading spaces; the
        // exact match keeps the assert tight enough to discriminate the
        // generated `true` script from any other 'true' substring that may
        // appear in headers / settings (e.g. fail-fast=true).
        $this->assertStringContainsString("     true\n", $this->getActualOutput());
    }

    /** @test */
    public function it_outputs_json_format()
    {
        // Discard stderr: in v3.2 structured formats route progress to stderr;
        // mixing it into stdout would break json_decode.
        passthru("$this->alfil job phpcs_src --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $decoded = json_decode($output, true);
        $this->assertNotNull($decoded, 'Output is not valid JSON: ' . $output);
        $this->assertArrayHasKey('jobs', $decoded);
    }

    /**
     * In a repository with a file for each mode to find: one committed in the
     * branch, one staged and one that is new to git.
     *
     * @test
     * @dataProvider executionModes
     */
    public function it_gives_a_single_job_the_files_of_the_mode(string $flag, string $command)
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['main-branch' => 'master'])
            ->setV3Flows(['qa' => ['jobs' => ['lint_job']]])
            ->setV3Jobs([
                'lint_job' => ['type' => 'custom', 'executable-path' => 'true', 'paths' => ['src'], 'accelerable' => true],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $alfil = realpath($this->alfil) . ' job lint_job --config=' . realpath($this->configPath);

        $this->setUpGitSandbox();
        mkdir('src');
        touch('src/Branch.php');
        shell_exec('git checkout --quiet -b feature && git add src && git commit --quiet -m feature');
        touch('src/Staged.php');
        shell_exec('git add src');
        touch('src/Untracked.php');
        passthru("$alfil $flag --dry-run --format=json 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame($command, json_decode($this->getActualOutput(), true)['jobs'][0]['command']);
    }

    public function executionModes(): array
    {
        return [
            'full'        => ['', 'true src'],
            'fast'        => ['--fast', 'true src/Staged.php'],
            'fast-branch' => ['--fast-branch', 'true src/Branch.php src/Staged.php'],
            'fast-dirty'  => ['--fast-dirty', 'true src/Staged.php src/Untracked.php'],
        ];
    }

    /** @test */
    public function it_exits_with_error_for_undefined_job()
    {
        passthru("$this->alfil job nonexistent --config=$this->configPath 2>&1", $exitCode);

        $this->assertNotEquals(0, $exitCode);
        $this->assertStringContainsString('is not defined', $this->getActualOutput());
    }

    // ─── 3.2 · new native job types (php-cs-fixer, rector) ────────────

    /**
     * 3.7 — `cores: N` on a `pest` job only means something alongside
     * `--parallel`: the flag is ParaTest's and Pest ignores it on its own. The
     * allocator pins `cores` for every job that declares it, so without a guard
     * the binary emitted a lone `--processes=N`.
     *
     * @test
     */
    public function pest_cores_only_emits_processes_when_parallel_is_on()
    {
        // The flow's `processes` is the absolute ceiling for `cores`, so the
        // budget has to leave room for 3 or the assertion would be measuring
        // the clamp instead of the guard under test.
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => 4])
            ->setV3Flows(['qa' => ['jobs' => ['pest_serial', 'pest_parallel']]])
            ->setV3Jobs([
                'pest_serial'   => ['type' => 'pest', 'executable-path' => '/bin/echo', 'cores' => 2],
                'pest_parallel' => ['type' => 'pest', 'executable-path' => '/bin/echo', 'parallel' => true, 'cores' => 3],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $output = $this->getActualOutput();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('/bin/echo --parallel --processes=3', $output);
        $this->assertDoesNotMatchRegularExpression(
            '#/bin/echo --processes=\d#',
            $output,
            'A non-parallel pest job must not carry --processes'
        );
    }

    /**
     * `cores` never gives a tool more threads than the run has, as it did up to
     * 3.2.0. With room to spare, it gives the ones the job asks for.
     *
     * @test
     * @dataProvider threadBudgets
     */
    public function cores_reach_the_tool_clamped_to_the_processes_of_the_run(int $processes, int $threads)
    {
        $job = static function (string $type, array $keys): array {
            return ['type' => $type, 'executable-path' => $type, 'cores' => 8] + $keys;
        };
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => $processes])
            ->setV3Flows(['qa' => ['jobs' => ['phpcs', 'phpcbf', 'parallel-lint', 'paratest', 'psalm', 'pest']]])
            ->setV3Jobs([
                'phpcs'         => $job('phpcs', ['paths' => ['src']]),
                'phpcbf'        => $job('phpcbf', ['paths' => ['src']]),
                'parallel-lint' => $job('parallel-lint', ['paths' => ['src']]),
                'paratest'      => $job('paratest', []),
                'psalm'         => $job('psalm', ['paths' => ['src']]),
                'pest'          => $job('pest', ['parallel' => true]),
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            [
                "phpcs --parallel=$threads src",
                "phpcbf --parallel=$threads src",
                "parallel-lint -j $threads src",
                "paratest --processes=$threads",
                "psalm --threads=$threads src",
                "pest --parallel --processes=$threads",
            ],
            array_column(json_decode($this->getActualOutput(), true)['jobs'], 'command')
        );
    }

    public function threadBudgets(): array
    {
        return [
            'processes == 1'     => [1, 1],
            'processes < cores'  => [2, 2],
            'processes == cores' => [8, 8],
            'processes > cores'  => [10, 8],
        ];
    }

    /**
     * 3.2 — `type: php-cs-fixer` builds a command that calls the binary's
     * `fix` subcommand against the configured `paths`.
     *
     * @test
     */
    public function php_cs_fixer_job_dry_run_emits_fix_subcommand_with_dry_run_flag()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['cs_fixer']]])
            ->setV3Jobs([
                'cs_fixer' => [
                    'type'           => 'php-cs-fixer',
                    'executable-path' => '/bin/echo',
                    'paths'          => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $output = $this->getActualOutput();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('/bin/echo fix', $output);
        $this->assertStringContainsString('src', $output);
    }

    /**
     * 3.2 — `type: rector` builds a command that calls the binary's `process`
     * subcommand against the configured `paths` and honours the `dry-run` key.
     *
     * @test
     */
    public function rector_job_dry_run_emits_process_subcommand_over_paths()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['rector_job']]])
            ->setV3Jobs([
                'rector_job' => [
                    'type'           => 'rector',
                    'executable-path' => '/bin/echo',
                    'paths'          => ['src'],
                    'dry-run'        => true,
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $output = $this->getActualOutput();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('/bin/echo process', $output);
        $this->assertStringContainsString('--dry-run', $output);
        $this->assertStringContainsString('src', $output);
    }

    /**
     * BUG-28 — `--memory-warn-above` / `--memory-fail-above` on the `job` command
     * used to be parsed into the request but never applied (inert), unlike the
     * working `--warn-after` / `--fail-after`. The fix wires them to the job's
     * memory threshold in `JobRunner::prepare()`, embedded in the `.phar`.
     * Without it compiled into the bundled binary the flags vanish and the
     * job's `memoryThreshold` stays null here.
     *
     * Asserts the threshold reaches the job (warnAbove/failAbove surface
     * unconditionally once configured). The limits are far above what the job
     * can use: with 1 and 2 MB the run failed now and then, when the sampler
     * read some 22 MB for a `true`. Covers AC-001/AC-002.
     *
     * @test
     */
    public function memory_threshold_cli_overrides_reach_the_job_over_the_phar()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['qjob']]])
            ->setV3Jobs(['qjob' => ['type' => 'custom', 'script' => 'true']]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru(
            "$this->alfil job qjob --memory-warn-above=4096 --memory-fail-above=8192 --stats --format=json --config=$this->configPath 2>/dev/null",
            $exitCode
        );

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertNotNull($decoded, 'Output is not valid JSON: ' . $this->getActualOutput());

        $threshold = $decoded['jobs'][0]['memoryThreshold'] ?? null;
        $this->assertNotNull(
            $threshold,
            'CLI memory overrides did not reach the job — BUG-28: the flags were inert on `job`.'
        );
        $this->assertSame(4096, $threshold['warnAbove']);
        $this->assertSame(8192, $threshold['failAbove']);
    }

    /**
     * The hard limits of a job against what the binary measures by itself: a
     * process that only lasts 1.1 s, and takes more than 5 MB because it is PHP.
     * It ends well, and it is the limit that fails the run.
     *
     * @test
     * @dataProvider hardLimits
     */
    public function a_job_that_ends_well_fails_the_run_when_it_crosses_a_hard_limit(
        string $flags,
        int $expectedExit,
        ?string $timeReason,
        ?string $memoryReason
    ) {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['qjob']]])
            ->setV3Jobs([
                'qjob' => [
                    'type'       => 'custom',
                    'script'     => PHP_BINARY . " -r 'usleep(1100000);'",
                    'fail-after' => 60,
                    'memory'     => ['fail-above' => 8192],
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil job qjob $flags --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $job = json_decode($this->getActualOutput(), true)['jobs'][0];
        $this->assertSame($expectedExit, $exitCode);
        $this->assertSame([$expectedExit === 0, 0], [$job['success'], $job['exitCode']]);
        $this->assertSame($timeReason, $job['threshold']['reason']);
        $this->assertSame($memoryReason, $job['memoryThreshold']['reason']);
    }

    public function hardLimits(): array
    {
        return [
            'none crossed'   => ['', 0, null, null],
            'time crossed'   => ['--fail-after=1', 1, 'exceeded fail-after', null],
            'memory crossed' => ['--memory-fail-above=5', 1, null, 'exceeded fail-above'],
        ];
    }

    /**
     * BUG-29 — `--ignore-errors-on-exit` on the `job` command was declared but
     * never read from the CLI (inert), unlike the config key. The fix wires it
     * through JobRunner::prepare to the job, embedded in the `.phar`. Without it
     * compiled into the bundled binary the flag vanishes and a failing job still
     * exits 1 here. Covers AC-001/AC-003.
     *
     * @test
     */
    public function ignore_errors_on_exit_cli_flag_forces_exit_zero_over_the_phar()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['failing']]])
            ->setV3Jobs(['failing' => ['type' => 'custom', 'script' => 'false']]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        // Baseline: the failing job exits non-zero without the flag.
        passthru("$this->alfil job failing --config=$this->configPath 2>/dev/null", $withoutFlag);
        $this->assertNotEquals(0, $withoutFlag, 'a failing job must exit non-zero without the flag');

        // With the flag the command tolerates the job's failure and exits 0.
        passthru(
            "$this->alfil job failing --ignore-errors-on-exit --config=$this->configPath 2>/dev/null",
            $withFlag
        );
        $this->assertSame(
            0,
            $withFlag,
            '--ignore-errors-on-exit must force exit 0 — BUG-29: the flag was inert on `job`.'
        );
    }

    /**
     * BUG-26 — the literal reproduction: three Jest shards sharing a base via
     * `extends`, each adding its own `other-arguments`. In legacy mode (custom
     * job without `paths`) `other-arguments` used to be dropped, so the three
     * shards built the identical `yarn tests:ci` command. The fix lives in
     * `src/Jobs/CustomJob.php`, embedded in the `.phar`; without it compiled
     * into the bundled binary the three commands collapse and this fails.
     *
     * Covers AC-004 (extends + other-arguments → 3 distinct commands) and
     * AC-005 (fix exercised over the `.phar`).
     *
     * @test
     */
    public function custom_legacy_extends_shards_build_distinct_commands_in_dry_run()
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['jest_ci_shard_1', 'jest_ci_shard_2', 'jest_ci_shard_3']]])
            ->setV3Jobs([
                'jest_base'       => ['type' => 'custom', 'script' => 'yarn tests:ci'],
                'jest_ci_shard_1' => ['extends' => 'jest_base', 'other-arguments' => '--shard 1/3'],
                'jest_ci_shard_2' => ['extends' => 'jest_base', 'other-arguments' => '--shard 2/3'],
                'jest_ci_shard_3' => ['extends' => 'jest_base', 'other-arguments' => '--shard 3/3'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $output = $this->getActualOutput();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('yarn tests:ci --shard 1/3', $output);
        $this->assertStringContainsString('yarn tests:ci --shard 2/3', $output);
        $this->assertStringContainsString('yarn tests:ci --shard 3/3', $output);
    }
}
