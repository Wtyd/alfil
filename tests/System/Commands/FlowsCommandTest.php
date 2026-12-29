<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;

class FlowsCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
    }

    /**
     * Build a fixture with three normal flows and a meta-flow ci-pack.
     */
    private function buildMultiFlowFixture(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'qa'      => ['jobs' => ['job_a', 'job_b']],
                'lint'    => ['jobs' => ['job_b', 'job_c']],
                'tests'   => ['jobs' => ['job_d']],
                'ci-pack' => [
                    'flows'   => ['qa', 'lint'],
                    'options' => ['processes' => 4, 'fail-fast' => true],
                ],
            ])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'true'],
                'job_b' => ['type' => 'custom', 'script' => 'true'],
                'job_c' => ['type' => 'custom', 'script' => 'true'],
                'job_d' => ['type' => 'custom', 'script' => 'true'],
            ])
            ->buildInFileSystem();
    }

    /**
     * Fixture with a normal flow `qa` that declares an `on` map (branch-driven
     * execution mode) and a second normal flow `lint` without `on`.
     */
    private function buildBranchDrivenFixture(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'qa' => [
                    'on' => [
                        'master' => ['execution' => 'full'],
                        '*'      => ['execution' => 'fast-branch'],
                    ],
                    'jobs' => ['job_a', 'job_b'],
                ],
                'lint' => ['jobs' => ['job_b', 'job_c']],
            ])
            ->setV3Jobs([
                'job_a' => ['type' => 'custom', 'script' => 'true'],
                'job_b' => ['type' => 'custom', 'script' => 'true'],
                'job_c' => ['type' => 'custom', 'script' => 'true'],
            ])
            ->buildInFileSystem();
    }

    /** @test */
    public function single_flow_degenerate_runs_as_a_normal_flow()
    {
        $this->buildMultiFlowFixture();

        $this->artisan("flows qa --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('passed');
    }

    /** @test */
    public function single_flow_degenerate_omits_flows_field_in_json()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows qa --format=json --config=$this->configPath");
        $this->assertSame('qa', $output['flow']);
        $this->assertArrayNotHasKey('flows', $output);
    }

    /**
     * Canonical equivalence guard for `flow X` ≡ `flows X`.
     *
     * Uses a *maximal* (kitchen-sink) fixture that lights up every flow-entry
     * attribute at once — exclude-files, only-files, `needs`, and the
     * needs↔admission interaction — and compares the *whole normalized
     * payload*, not a hand-picked subset of fields. This is what makes the
     * test future-proof: any attribute dropped while a carrier object crosses
     * the `prepareMultiple → FlowPlan → FlowsCommand` boundary shows up as a
     * diff, including an attribute that does not exist yet when this test was
     * written. The previous version used an attribute-free fixture and a
     * three-field comparison, so it stayed green while the entry-attrs were
     * silently lost (the bug this guard now closes).
     *
     * @test
     */
    public function single_flow_degenerate_matches_flow_command_output()
    {
        $dir = $this->buildKitchenSinkFixture();

        $flowOut  = $this->runFlowJson("flow qa --files=$dir/Touched.php --format=json --config=$this->configPath");
        $flowsOut = $this->runJson("flows qa --files=$dir/Touched.php --format=json --config=$this->configPath");

        // Top-level envelope (volatile totalTime excluded).
        foreach (['flow', 'success', 'executionMode', 'passed', 'failed', 'skipped'] as $key) {
            $this->assertSame($flowOut[$key], $flowsOut[$key], "envelope field `$key` must match across flow/flows");
        }
        $this->assertSame(
            $flowOut['effectiveOptions'],
            $flowsOut['effectiveOptions'],
            'effectiveOptions must be identical across `flow X` and `flows X`'
        );

        // Whole jobs payload, normalized (runtime-volatile fields stripped).
        // A dropped attribute (needs / skipped / skipReason / command / paths …)
        // surfaces here without the test having to anticipate which one.
        $this->assertSame(
            $this->normalizeJobs($flowOut['jobs']),
            $this->normalizeJobs($flowsOut['jobs']),
            'the full per-job payload must be identical across `flow X` and `flows X`'
        );

        $this->assertArrayNotHasKey('flows', $flowOut);
        $this->assertArrayNotHasKey('flows', $flowsOut);
    }

    /**
     * Maximal "kitchen-sink" fixture: a single normal flow `qa` whose entries
     * exercise every flow-entry attribute (FEAT-1 + FEAT-3) plus their
     * interaction. `--files` (created on disk) drives FAST mode so the
     * admission rules are evaluated.
     *
     *  - `excluded`   → exclude-files drops the only change-set file ⇒ skipped.
     *  - `only_miss`  → only-files matches nothing ⇒ skipped.
     *  - `dependent`  → needs `excluded`; its dependency is skipped ⇒ propagated.
     *  - `plain_runner` → no attrs ⇒ runs (the minimal common path inside the
     *    same fixture).
     *
     * @return string Absolute directory holding the change-set file.
     */
    private function buildKitchenSinkFixture(): string
    {
        $dir = getcwd() . '/' . self::TESTS_PATH . '/src/foo';
        @mkdir($dir, 0777, true);
        file_put_contents("$dir/Touched.php", "<?php\n");

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa' => [
                    'jobs' => [
                        ['job' => 'excluded', 'exclude-files' => ['**/Touched.php']],
                        ['job' => 'only_miss', 'only-files' => ['**/Other.php']],
                        ['job' => 'dependent', 'needs' => ['excluded']],
                        'plain_runner',
                    ],
                ],
            ])
            ->setV3Jobs([
                'excluded'     => ['type' => 'custom', 'script' => 'echo excluded', 'paths' => [$dir], 'accelerable' => true],
                'only_miss'    => ['type' => 'custom', 'script' => 'echo only', 'paths' => [$dir], 'accelerable' => true],
                'dependent'    => ['type' => 'custom', 'script' => 'echo dep'],
                'plain_runner' => ['type' => 'custom', 'script' => 'echo run'],
            ])
            ->buildInFileSystem();

        return $dir;
    }

    /**
     * Normalize a JSON v2 `jobs` array for equivalence comparison: drop the
     * runtime-volatile fields and index by job name (order-independent).
     *
     * @param array<int, array<string, mixed>> $jobs
     * @return array<string, array<string, mixed>>
     */
    private function normalizeJobs(array $jobs): array
    {
        $volatile = ['time', 'duration', 'startedAt', 'endedAt', 'memoryPeak', 'memoryReserved'];
        $byName = [];
        foreach ($jobs as $job) {
            foreach ($volatile as $key) {
                unset($job[$key]);
            }
            $byName[$job['name']] = $job;
        }
        ksort($byName);
        return $byName;
    }

    /**
     * @return array<string, mixed>
     */
    private function runFlowJson(string $command): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'flowjson_');
        try {
            $this->artisan(trim("$command --output=$tmp"));
            $payload = (string) file_get_contents($tmp);
            $decoded = json_decode($payload, true);
            $this->assertIsArray($decoded, "Expected JSON for flow at $tmp, got:\n$payload");
            return $decoded;
        } finally {
            @unlink($tmp);
        }
    }

    /** @test */
    public function ad_hoc_mode_concatenates_flow_names_in_identifier()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows qa lint --format=json --config=$this->configPath");
        $this->assertSame('qa+lint', $output['flow']);
        $this->assertSame(['qa', 'lint'], $output['flows']);
    }

    /** @test */
    public function ad_hoc_mode_dedups_shared_jobs()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows qa lint --format=json --config=$this->configPath");

        $names = array_column($output['jobs'], 'name');
        $this->assertSame(['job_a', 'job_b', 'job_c'], $names);
    }

    /** @test */
    public function the_given_files_are_shared_out_among_the_jobs_of_every_flow(): void
    {
        $src = self::TESTS_PATH . '/src';
        $lib = self::TESTS_PATH . '/lib';
        @mkdir($src);
        @mkdir($lib);
        touch("$src/A.php");
        touch("$lib/B.php");
        // The default double finds no file in any directory.
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $job = ['type' => 'custom', 'executable-path' => 'echo', 'accelerable' => true];
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['in_both']], 'lint' => ['jobs' => ['in_both', 'in_one']]])
            ->setV3Jobs(['in_both' => $job + ['paths' => [$src]], 'in_one' => $job + ['paths' => [$lib]]])
            ->buildInFileSystem();

        $output = $this->runJson("flows qa lint --files=$src/A.php,$lib/B.php --format=json --config=$this->configPath");

        $this->assertSame(['in_both', 'in_one'], array_column($output['jobs'], 'name'));
        $this->assertSame(["echo $src/A.php", "echo $lib/B.php"], array_column($output['jobs'], 'command'));
        $this->assertSame(2, $output['inputFiles']['totalValid']);
    }

    /** @test */
    public function declarative_mode_expands_meta_flow()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows ci-pack --format=json --config=$this->configPath");

        $this->assertSame('ci-pack', $output['flow']);
        $this->assertSame(['qa', 'lint'], $output['flows']);
        $this->assertSame(['job_a', 'job_b', 'job_c'], array_column($output['jobs'], 'name'));
    }

    /** @test */
    public function declarative_mode_applies_meta_flow_options_in_trace()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows ci-pack --format=json --config=$this->configPath");

        $this->assertSame(4, $output['effectiveOptions']['processes']['value']);
        $this->assertSame('flows.ci-pack.options', $output['effectiveOptions']['processes']['source']);
        $this->assertTrue($output['effectiveOptions']['failFast']['value']);
        $this->assertSame('flows.ci-pack.options', $output['effectiveOptions']['failFast']['source']);
    }

    /**
     * A process of its own: the warning goes to stderr, which artisan() loses.
     *
     * @test
     */
    public function mixed_mode_ignores_meta_flow_options_and_emits_warning()
    {
        $this->buildMultiFlowFixture();

        $process = new Process(
            [PHP_BINARY, getcwd() . '/alfil', 'flows', 'ci-pack', 'tests', 'ci-pack', '--format=json', "--config=$this->configPath"]
        );
        $process->run();
        $output = json_decode($process->getOutput(), true);

        $this->assertSame('ci-pack+tests', $output['flow']);
        $this->assertSame(['qa', 'lint', 'tests'], $output['flows']);
        $this->assertSame(['value' => 1, 'source' => 'flows.options'], $output['effectiveOptions']['processes']);
        $this->assertSame(['value' => false, 'source' => 'flows.options'], $output['effectiveOptions']['failFast']);
        // `tests` declares no options: there is nothing of it to ignore.
        $warning = "⚠️  Options declared in 'ci-pack' are ignored in multi-flow runs.\n"
            . "  Effective options come from flows.options + CLI; see header below.\n";
        $this->assertSame(1, substr_count($process->getErrorOutput(), $warning), $process->getErrorOutput());
    }

    /**
     * One line and nothing else: in 3.8.1 the exception escaped with its trace.
     *
     * @test
     * @dataProvider configurationsThatAreNotAnArray
     */
    public function it_rejects_a_configuration_that_does_not_return_an_array(string $php)
    {
        $this->configurationFileBuilder->setBody($php)->buildInFileSystem();

        $this->artisan("flows qa --config=$this->configPath")
            ->assertExitCode(1)
            ->matchesRegularExpression('/\APHP configuration file does not return an array\.\R\z/');
    }

    /** @return array<string, array{0: string}> */
    public function configurationsThatAreNotAnArray(): array
    {
        return [
            'a string'  => ["return 'no';"],
            'a number'  => ['return 42;'],
            'null'      => ['return null;'],
            'true'      => ['return true;'],
            'no return' => ['$config = [];'],
        ];
    }

    /** @test */
    public function aborts_when_a_flow_name_is_unknown()
    {
        $this->buildMultiFlowFixture();

        $this->artisan("flows qa nope --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("Flow 'nope' is not defined")
            ->containsStringInOutput('Available flows');
    }

    /** @test */
    public function cli_processes_overrides_everything_in_trace()
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows ci-pack --processes=12 --format=json --config=$this->configPath");

        $this->assertSame(12, $output['effectiveOptions']['processes']['value']);
        $this->assertSame('cli', $output['effectiveOptions']['processes']['source']);
    }

    /**
     * @test
     * @dataProvider jobFilters
     */
    public function the_job_filters_apply_to_the_merged_union(string $filter)
    {
        $this->buildMultiFlowFixture();

        $output = $this->runJson("flows qa lint $filter --format=json --config=$this->configPath");

        $names = array_column($output['jobs'], 'name');
        $this->assertSame(['job_a', 'job_c'], $names);
    }

    /** @return array<string, array{0: string}> factors-flow-options.md §1 */
    public function jobFilters(): array
    {
        return [
            'exclude'                 => ['--exclude-jobs=job_b'],
            'only · in another order' => ['--only-jobs=job_c,job_a'],
        ];
    }

    /**
     * @test
     * @dataProvider \Tests\System\Commands\FlowCommand\FastDirtyTest::flagsThatExcludeEachOther
     */
    public function aborts_when_two_flags_pick_the_files(string $flags, string $named)
    {
        $this->buildMultiFlowFixture();

        $this->artisan("flows qa lint $flags --config=$this->configPath")
            ->expectsOutput("$named are mutually exclusive")
            ->notContainsStringInOutput('job_a')
            ->assertExitCode(1);
    }

    // ─── Branch-driven execution mode (`on`) in single-flow degenerate ───
    // Regression guard: `flows qa` must resolve `on` exactly like `flow qa`.

    /** @test T1: literal branch match resolves to its mode */
    public function single_flow_on_resolves_full_for_literal_branch_match()
    {
        $this->buildBranchDrivenFixture();

        $output = $this->runJson("flows qa --branch=master --format=json --config=$this->configPath");

        $this->assertSame('full', $output['executionMode']);
        $this->assertSame('flows.qa.on', $output['effectiveOptions']['executionMode']['source']);
    }

    /** @test T2: catch-all match resolves to its mode */
    public function single_flow_on_resolves_fast_branch_for_catch_all()
    {
        $this->buildBranchDrivenFixture();

        $output = $this->runJson("flows qa --branch=feature/x --format=json --config=$this->configPath");

        $this->assertSame('fast-branch', $output['executionMode']);
        $this->assertSame('flows.qa.on', $output['effectiveOptions']['executionMode']['source']);
    }

    /** @test T3: CLI mode flag precedes `on` */
    public function single_flow_cli_mode_flag_wins_over_on()
    {
        $this->buildBranchDrivenFixture();

        $output = $this->runJson("flows qa --branch=master --fast --format=json --config=$this->configPath");

        $this->assertSame('fast', $output['executionMode']);
        $this->assertSame('cli', $output['effectiveOptions']['executionMode']['source']);
    }

    /** @test T4: --branch is accepted and inert when the flow declares no `on` */
    public function single_flow_without_on_accepts_branch_flag()
    {
        $this->buildBranchDrivenFixture();

        $this->artisan("flows lint --branch=whatever --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('passed');
    }

    /** @test T5: `flows qa` resolves the same mode as `flow qa` (the documented equivalence) */
    public function single_flow_on_matches_flow_command_execution_mode()
    {
        $this->buildBranchDrivenFixture();

        $flowOut  = $this->runFlowJson("flow qa --branch=feature/x --format=json --config=$this->configPath");
        $flowsOut = $this->runJson("flows qa --branch=feature/x --format=json --config=$this->configPath");

        $this->assertSame($flowOut['executionMode'], $flowsOut['executionMode']);
        $this->assertSame(
            $flowOut['effectiveOptions']['executionMode'],
            $flowsOut['effectiveOptions']['executionMode'],
            'executionMode resolution must be identical across `flow X` and `flows X` when the flow declares `on`'
        );
    }

    /** @test T6: multi-flow runs intentionally ignore per-flow `on` */
    public function multi_flow_ignores_per_flow_on()
    {
        $this->buildBranchDrivenFixture();

        $output = $this->runJson("flows qa lint --branch=feature/x --format=json --config=$this->configPath");

        $this->assertNotSame('flows.qa.on', $output['effectiveOptions']['executionMode']['source']);
    }

    // ─── FEAT-1 / FEAT-3 entry-attrs must propagate through `flows` ───
    // Regression guard: before the fix, `flows` flattened the merged jobs to
    // plain strings and lost needs / only-files / exclude-files + the
    // dependency graph. `flows X` must behave like `flow X` for these.

    /**
     * Fixture with a `qa` flow that chains jobs via `needs`. `upstream` fails,
     * so `downstream` (needs upstream) must be skipped while `independent`
     * (no needs) still runs.
     */
    private function buildNeedsFixture(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa' => [
                    'jobs' => [
                        'upstream',
                        ['job' => 'downstream', 'needs' => ['upstream']],
                        'independent',
                    ],
                ],
            ])
            ->setV3Jobs([
                'upstream'    => ['type' => 'custom', 'script' => 'exit 1'],
                'downstream'  => ['type' => 'custom', 'script' => 'echo never'],
                'independent' => ['type' => 'custom', 'script' => 'echo ok'],
            ])
            ->buildInFileSystem();
    }

    /** @test C1: `flows qa` propagates `needs` skip when the upstream fails */
    public function single_flow_needs_skips_dependent_when_upstream_fails()
    {
        $this->buildNeedsFixture();

        $output = $this->runJson("flows qa --format=json --config=$this->configPath");

        $jobs = $this->indexJobs($output['jobs']);
        $this->assertFalse($jobs['upstream']['success'], 'upstream is expected to fail');
        $this->assertTrue($jobs['downstream']['skipped'], 'downstream must be skipped — its `needs` failed');
        $this->assertSame('needs upstream failed', $jobs['downstream']['skipReason']);
        $this->assertSame(['upstream'], $jobs['downstream']['needs'], '`needs` field must be present in JSON v2');
        $this->assertFalse($jobs['independent']['skipped'], 'independent job has no needs and must run');
    }

    /** @test C1: the documented equivalence — `flows qa` ≡ `flow qa` for `needs` */
    public function single_flow_needs_matches_flow_command()
    {
        $this->buildNeedsFixture();

        $flowOut  = $this->runFlowJson("flow qa --format=json --config=$this->configPath");
        $flowsOut = $this->runJson("flows qa --format=json --config=$this->configPath");

        $flow  = $this->indexJobs($flowOut['jobs']);
        $flows = $this->indexJobs($flowsOut['jobs']);

        foreach (['upstream', 'downstream', 'independent'] as $name) {
            $this->assertSame(
                $flow[$name]['skipped'],
                $flows[$name]['skipped'],
                "`$name` skipped state must match across flow/flows"
            );
            $this->assertSame(
                $flow[$name]['skipReason'],
                $flows[$name]['skipReason'],
                "`$name` skipReason must match across flow/flows"
            );
            $this->assertSame(
                $flow[$name]['needs'] ?? null,
                $flows[$name]['needs'] ?? null,
                "`$name` needs field must match across flow/flows"
            );
        }
    }

    /**
     * Fixture for admission rules. `lint_foo` declares `exclude-files` that
     * drops every file in the change set, so the job must be skipped. Files
     * are created on disk because `--files` ignores non-existent paths.
     *
     * @return string Absolute directory holding the change-set files.
     */
    private function buildAdmissionFixture(): string
    {
        $dir = getcwd() . '/' . self::TESTS_PATH . '/src/foo';
        @mkdir($dir, 0777, true);
        file_put_contents("$dir/Skip.php", "<?php\n");

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'lint_foo', 'exclude-files' => ['**/Skip.php']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'lint_foo' => ['type' => 'custom', 'script' => 'true', 'paths' => [$dir], 'accelerable' => true],
            ])
            ->buildInFileSystem();

        return $dir;
    }

    /** @test C2: `flows qa` skips a job by `exclude-files` exactly like `flow qa` */
    public function single_flow_exclude_files_skips_job_like_flow_command()
    {
        $dir = $this->buildAdmissionFixture();

        $flowOut  = $this->runFlowJson("flow qa --files=$dir/Skip.php --format=json --config=$this->configPath");
        $flowsOut = $this->runJson("flows qa --files=$dir/Skip.php --format=json --config=$this->configPath");

        $flow  = $this->indexJobs($flowOut['jobs']);
        $flows = $this->indexJobs($flowsOut['jobs']);

        $this->assertTrue($flow['lint_foo']['skipped'], 'flow must skip lint_foo (every file matches exclude-files)');
        $this->assertSame(
            $flow['lint_foo']['skipped'],
            $flows['lint_foo']['skipped'],
            '`flows` must skip by exclude-files exactly like `flow`'
        );
        $this->assertSame(
            $flow['lint_foo']['skipReason'],
            $flows['lint_foo']['skipReason'],
            'admission skipReason must match across flow/flows'
        );
    }

    // ─── Multi-flow modes must propagate entry-attrs end-to-end ──────
    // The bug spanned every mode, but the legacy multi-flow tests use
    // attribute-free fixtures (job_a/b/c → script true), so they could not
    // observe the loss. These exercise needs across the merged union (ad-hoc),
    // through meta-flow expansion, and the topological ordering in mixed runs.

    /**
     * Fixture with several normal flows whose entries carry `needs`, plus a
     * meta-flow `ci`. `compile` fails so `pkg` (in a *different* flow than the
     * ones it merges with) must propagate the skip across the union.
     */
    private function buildMultiFlowAttrsFixture(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'build' => ['jobs' => [
                    'compile',
                    ['job' => 'pkg', 'needs' => ['compile']],
                ]
                ],
                'qa' => ['jobs' => [
                    'prep',
                    ['job' => 'tests', 'needs' => ['prep']],
                ]
                ],
                'deploy' => ['jobs' => [
                    ['job' => 'ship', 'needs' => ['verify']],
                    'verify',
                ]
                ],
                'ci' => ['flows' => ['build', 'qa']],
            ])
            ->setV3Jobs([
                'compile' => ['type' => 'custom', 'script' => 'exit 1'],
                'pkg'     => ['type' => 'custom', 'script' => 'echo pkg'],
                'prep'    => ['type' => 'custom', 'script' => 'echo prep'],
                'tests'   => ['type' => 'custom', 'script' => 'echo tests'],
                'ship'    => ['type' => 'custom', 'script' => 'echo ship'],
                'verify'  => ['type' => 'custom', 'script' => 'echo verify'],
            ])
            ->buildInFileSystem();
    }

    /** @test ad-hoc: `needs` propagates across the merged union of two flows */
    public function ad_hoc_multiflow_propagates_cross_flow_needs()
    {
        $this->buildMultiFlowAttrsFixture();

        $output = $this->runJson("flows build qa --format=json --config=$this->configPath");

        $this->assertSame(['build', 'qa'], $output['flows']);
        $jobs = $this->indexJobs($output['jobs']);
        $this->assertFalse($jobs['compile']['success'], 'compile must fail');
        $this->assertTrue($jobs['pkg']['skipped'], 'pkg (flow build) must propagate its failed `needs`');
        $this->assertSame('needs compile failed', $jobs['pkg']['skipReason']);
        $this->assertSame(['compile'], $jobs['pkg']['needs']);
        $this->assertFalse($jobs['tests']['skipped'], 'tests (flow qa) runs — its dependency prep passed');
        $this->assertSame(['prep'], $jobs['tests']['needs']);
    }

    /** @test declarative: a meta-flow propagates `needs` through expansion */
    public function declarative_multiflow_propagates_needs_through_expansion()
    {
        $this->buildMultiFlowAttrsFixture();

        $output = $this->runJson("flows ci --format=json --config=$this->configPath");

        $this->assertSame(['build', 'qa'], $output['flows']);
        $jobs = $this->indexJobs($output['jobs']);
        $this->assertTrue($jobs['pkg']['skipped'], 'pkg must propagate via needs after meta-flow expansion');
        $this->assertSame('needs compile failed', $jobs['pkg']['skipReason']);
    }

    /** @test mixed: the merged union is ordered topologically across flows */
    public function mixed_multiflow_orders_merged_jobs_topologically()
    {
        $this->buildMultiFlowAttrsFixture();

        $output = $this->runJson("flows ci deploy --format=json --config=$this->configPath");

        $this->assertSame(['build', 'qa', 'deploy'], $output['flows']);
        $names = array_column($output['jobs'], 'name');
        // `ship` declares `needs: [verify]` *before* verify in the flow; the
        // reconstructed graph must still emit verify first.
        $this->assertLessThan(
            array_search('ship', $names, true),
            array_search('verify', $names, true),
            'verify must precede ship (topological order across the aggregate)'
        );
        $jobs = $this->indexJobs($output['jobs']);
        $this->assertSame(['verify'], $jobs['ship']['needs']);
        $this->assertFalse($jobs['ship']['skipped'], 'ship runs — verify passed');
    }

    /**
     * Index a JSON v2 `jobs` array by job name.
     *
     * @param array<int, array<string, mixed>> $jobs
     * @return array<string, array<string, mixed>>
     */
    private function indexJobs(array $jobs): array
    {
        $byName = [];
        foreach ($jobs as $job) {
            $byName[$job['name']] = $job;
        }
        return $byName;
    }

    /**
     * Run a flows command with --format=json --output=tmpfile so we can decode the
     * structured payload from disk regardless of how Laravel-Zero buffers stdout.
     *
     * @return array<string, mixed>
     */
    private function runJson(string $command): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'flowsjson_');
        try {
            $this->artisan(trim("$command --output=$tmp"));
            $payload = (string) file_get_contents($tmp);
            $decoded = json_decode($payload, true);
            $this->assertIsArray($decoded, "Expected JSON output at $tmp, got:\n$payload");
            return $decoded;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * BUG-21 · casilla #6 — flag desconocido `--foo=bar` con `--config=X`.
     * Mismo comportamiento que `flow`: Symfony rechaza nativamente al
     * eliminarse el `ignoreValidationErrors()` vestigial.
     *
     * @test
     */
    public function unknown_long_option_with_value_returns_exit_1(): void
    {
        $this->buildMultiFlowFixture();

        $this->artisan("flows qa --foo=bar --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('--foo')
            ->notContainsStringInOutput('Settings:');
    }

    /**
     * BUG-21 · casilla #7 — `flows` tampoco soporta `--` (igual que `flow`).
     *
     * @test
     */
    public function dash_dash_separator_is_rejected_with_custom_message(): void
    {
        $this->buildMultiFlowFixture();

        $this->artisan("flows qa --config=$this->configPath -- something")
            ->assertExitCode(1)
            ->containsStringInOutput('flows')
            ->containsStringInOutput('does not support')
            ->containsStringInOutput('--')
            ->notContainsStringInOutput('Settings:');
    }
}
