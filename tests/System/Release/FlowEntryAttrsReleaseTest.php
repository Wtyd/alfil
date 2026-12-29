<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * Release tests for the v3.4 epic `flow-entry-attrs`: per-flow-entry
 * attributes that compose with the execution mode.
 *  - FEAT-1: declarative `only-files` / `exclude-files` admission rules.
 *  - FEAT-2: branch-driven execution mode (`flows.<X>.on`).
 *  - FEAT-3 + BUG-19: `needs` propagation when an upstream is admission-skipped.
 *
 * @group release
 */
class FlowEntryAttrsReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    // ─── FEAT-1 · only-files / exclude-files ─────────────────────────

    /** @test */
    public function phar_runs_flow_with_only_files_admission_rule(): void
    {
        // CWD-relative paths so the `only-files` glob matches the same string
        // the InputFilesResolver shapes back to the user
        // (InputFilesResolver::shapeForUser keeps relative entries relative).
        $tests = self::TESTS_PATH;
        $srcFoo = "$tests/src/foo";
        $srcOther = "$tests/src/other";
        @mkdir($srcFoo, 0777, true);
        @mkdir($srcOther, 0777, true);
        file_put_contents("$srcFoo/Match.php", "<?php\n");
        file_put_contents("$srcOther/Other.php", "<?php\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'lint_foo', 'only-files' => ["$tests/src/foo/**"]],
                        ['job' => 'lint_other', 'only-files' => ["$tests/src/other/**"]],
                    ],
                ],
            ])
            ->setV3Jobs([
                'lint_foo'   => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
                'lint_other' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcOther], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --files=%s/Match.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcFoo,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertFalse($byName['lint_foo']['skipped'], 'lint_foo must run when src/foo file is in the set');
        $this->assertTrue($byName['lint_other']['skipped'], 'lint_other must skip when no src/other file is in the set');
        $this->assertSame(
            'no files in the change set match its only-files rule',
            $byName['lint_other']['skipReason']
        );
    }

    /**
     * FEAT-1 — `exclude-files` filters specific files from the admitted set.
     * The job still runs when at least one file survives both `only-files`
     * and `exclude-files`.
     *
     * @test
     */
    public function phar_runs_flow_with_exclude_files_admission_rule(): void
    {
        $tests = self::TESTS_PATH;
        $srcFoo = "$tests/src/foo";
        @mkdir($srcFoo, 0777, true);
        file_put_contents("$srcFoo/Keep.php", "<?php\n");
        file_put_contents("$srcFoo/Skip.php", "<?php\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        [
                            'job'           => 'lint_foo',
                            'only-files'    => ["$tests/src/foo/**"],
                            'exclude-files' => ['**/Skip.php'],
                        ],
                    ],
                ],
            ])
            ->setV3Jobs([
                'lint_foo' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --files=%s/Keep.php,%s/Skip.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcFoo,
            $srcFoo,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertFalse(
            $byName['lint_foo']['skipped'],
            'lint_foo must run because Keep.php survives the exclude-files filter'
        );
    }

    /**
     * FEAT-1 — when only `exclude-files` is declared and every change-set file
     * matches it, the job skips with the literal reason emitted by
     * FlowPreparer::admissionSkipMessage() for the exclude-only branch.
     *
     * @test
     */
    public function phar_skips_job_when_exclude_files_drops_every_match(): void
    {
        $tests = self::TESTS_PATH;
        $srcFoo = "$tests/src/foo";
        @mkdir($srcFoo, 0777, true);
        file_put_contents("$srcFoo/Skip.php", "<?php\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        [
                            'job'           => 'lint_foo',
                            'exclude-files' => ['**/Skip.php'],
                        ],
                    ],
                ],
            ])
            ->setV3Jobs([
                'lint_foo' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --files=%s/Skip.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcFoo,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertTrue(
            $byName['lint_foo']['skipped'],
            'lint_foo must skip when every change-set file is filtered by exclude-files'
        );
        $this->assertSame(
            'every file in the change set is filtered by its exclude-files rule',
            $byName['lint_foo']['skipReason']
        );
    }

    /**
     * BUG-51 — the `{a,b}` alternation glob-syntax.md documents. Up to 4.1 the
     * matcher handed the braces to fnmatch, which has none: an `only-files`
     * with braces never admitted the job, and an `exclude-files` with braces
     * never excluded anything.
     *
     * @test
     */
    public function phar_expands_braces_in_only_files_and_exclude_files(): void
    {
        $tests = self::TESTS_PATH;
        $srcFoo = "$tests/src/foo";
        @mkdir($srcFoo, 0777, true);
        file_put_contents("$srcFoo/App.vue", "<template/>\n");
        file_put_contents("$srcFoo/composer.lock", "{}\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'front', 'only-files' => ['**/*.{js,ts,vue,json}']],
                        ['job' => 'deps', 'exclude-files' => ['**/*.{vue,lock}']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'front' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
                'deps'  => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --files=%s/App.vue,%s/composer.lock --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcFoo,
            $srcFoo,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertFalse($byName['front']['skipped'], 'App.vue matches **/*.{js,ts,vue,json}');
        $this->assertTrue($byName['deps']['skipped'], 'App.vue and composer.lock both match **/*.{vue,lock}');
        $this->assertSame(
            'every file in the change set is filtered by its exclude-files rule',
            $byName['deps']['skipReason']
        );
    }

    // ─── FEAT-2 · branch-driven execution mode ───────────────────────

    /**
     * The example of `configuration/flows.md`, "Composition with per-entry
     * admission rules": the branch says in which mode the flow runs, and the rule
     * of each entry whether its job does. Each job writes down the files it gets,
     * because the mode the report shows does not prove what a job ran over.
     *
     * @test
     * @dataProvider changesOnABranch
     *
     * @param string[] $expectedRuns
     */
    public function phar_runs_each_job_over_what_its_branch_changed(
        string $command,
        string $branch,
        string $changedFile,
        string $expectedMode,
        array $expectedRuns
    ): void {
        $job = static function (string $name, string $path, bool $accelerable = true): array {
            return [
                'script'      => "echo >> seen $name",
                'paths'       => [$path],
                'accelerable' => $accelerable,
            ];
        };
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['main-branch' => 'master'])
            ->setV3Flows([
                'ci' => [
                    'on'   => ['master' => ['execution' => 'full'], '*' => ['execution' => 'fast-branch']],
                    'jobs' => [
                        ['job' => 'phpstan_src', 'only-files' => ['src/**']],
                        ['job' => 'phpunit_backend', 'only-files' => ['src/**', 'tests/**']],
                        ['job' => 'eslint_frontend', 'only-files' => ['resources/js/**']],
                    ],
                ],
            ])
            ->addV3Job('phpstan_src', 'custom', $job('phpstan_src', 'src'))
            ->addV3Job('phpunit_backend', 'custom', $job('phpunit_backend', 'tests', false))
            ->addV3Job('eslint_frontend', 'custom', $job('eslint_frontend', 'resources/js'));
        $binary = $this->repositoryWithTheConfiguration();
        shell_exec('git checkout --quiet -b topic');
        @mkdir(dirname($changedFile), 0777, true);
        touch($changedFile);
        shell_exec("git add $changedFile && git commit --quiet -m change");

        exec("$binary $command --branch=$branch --format=json 2>/dev/null", $output, $exitCode);
        $report = json_decode(implode("\n", $output), true);

        $this->assertSame(
            [0, $expectedMode, 'flows.ci.on'],
            [$exitCode, $report['executionMode'], $report['effectiveOptions']['executionMode']['source']]
        );
        $this->assertSame($expectedRuns, @file('seen', FILE_IGNORE_NEW_LINES) ?: []);
    }

    /** factors-flow-entries.md §1 */
    public function changesOnABranch(): array
    {
        $backend = ['phpstan_src src/New.php', 'phpunit_backend tests'];
        $everything = ['phpstan_src src', 'phpunit_backend tests', 'eslint_frontend resources/js'];

        return [
            'flow, the code'               => ['flow ci', 'topic', 'src/New.php', 'fast-branch', $backend],
            'flows, the code'              => ['flows ci', 'topic', 'src/New.php', 'fast-branch', $backend],
            'flow, only the tests'         => ['flow ci', 'topic', 'tests/NewTest.php', 'fast-branch', ['phpunit_backend tests']],
            'flow, only the front end'     => [
                'flow ci', 'topic', 'resources/js/app.js', 'fast-branch', ['eslint_frontend resources/js/app.js'],
            ],
            'flow, a file of no job'       => ['flow ci', 'topic', 'composer.json', 'fast-branch', []],
            'flow, on the main branch'     => ['flow ci', 'master', 'src/New.php', 'full', $everything],
            'flows, on the main branch'    => ['flows ci', 'master', 'src/New.php', 'full', $everything],
        ];
    }

    /**
     * What CI checks out is often a commit and not a branch. Then there is
     * nothing to match `on` against and the run stops before any job; a run
     * that does not look at `on` never asks for the branch.
     *
     * @test
     * @dataProvider commandsOnADetachedHead
     */
    public function phar_stops_on_a_detached_head_only_when_it_has_to_match_on(
        string $environment,
        string $command,
        bool $runs
    ): void {
        $on = ['*' => ['execution' => 'full']];
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['plain']])
            ->setV3Flows([
                'plain'        => ['jobs' => ['lint']],
                'with_on'      => ['jobs' => ['lint'], 'on' => $on],
                'meta'         => ['flows' => ['with_on', 'plain']],
                'meta_with_on' => ['flows' => ['with_on', 'plain'], 'on' => $on],
            ])
            ->addV3Job('lint', 'custom', ['script' => 'echo ran >> seen']);
        $binary = $this->repositoryWithTheConfiguration();
        shell_exec('git checkout --quiet --detach');

        // On a CI runner the branch comes from a variable, ahead of git.
        exec("env -u GITHUB_REF_NAME $environment $binary $command 2> stderr", $output, $exitCode);

        $message = 'Could not determine current branch: detached HEAD.'
            . ' Use --branch=<name> or set the ALFIL_BRANCH environment variable.';
        $this->assertSame(
            $runs ? [0, true, ''] : [1, false, $message],
            [$exitCode, file_exists('seen'), trim((string) file_get_contents('stderr'))]
        );
        $this->assertSame($runs, $output !== [], 'stdout has nothing to report when nothing runs');
    }

    /** factors-flow-entries.md §2 */
    public function commandsOnADetachedHead(): array
    {
        return [
            'flow with on'                     => ['', 'flow with_on', false],
            'flows with on'                    => ['', 'flows with_on', false],
            'meta-flow with on'                => ['', 'flows meta_with_on', false],
            'flow with on, and --branch'       => ['', 'flow with_on --branch=topic', true],
            'flow with on, and ALFIL_BRANCH'   => ['ALFIL_BRANCH=topic', 'flow with_on', true],
            'flow without on'                  => ['', 'flow plain', true],
            'meta-flow without on'             => ['', 'flows meta', true],
            'several flows, one with on'       => ['', 'flows with_on plain', true],
            'job'                              => ['', 'job lint', true],
            'hook'                             => ['', 'hook:run pre-commit', true],
        ];
    }

    // ─── FEAT-3 + BUG-19 · needs propagation ──────────────────────────

    /**
     * BUG-19 — when an upstream is admission-skipped, the dependent with
     * `needs: [<upstream>]` must propagate the skip instead of running.
     *
     * This is the contract that the integration test
     * `FlowAdmissionPropagationTest` exercises in-process; here we verify the
     * same contract end-to-end against the compiled `.phar`. Without the fix
     * this test fails (B runs) — that is its purpose: it would not have
     * caught the bug if it had been written before the fix landed.
     *
     * @test
     */
    public function phar_propagates_skip_via_needs_when_upstream_is_admission_skipped(): void
    {
        $tests = self::TESTS_PATH;
        $srcOther = "$tests/src/other";
        @mkdir($srcOther, 0777, true);
        file_put_contents("$srcOther/Other.php", "<?php\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'upstream', 'only-files' => ["$tests/src/foo/**"]],
                        ['job' => 'downstream', 'needs' => ['upstream']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'upstream'   => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcOther], 'accelerable' => true],
                'downstream' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcOther], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        // src/other/Other.php is in the change set; `upstream` only matches
        // src/foo/** → admission-skip; `downstream` needs `upstream` → must
        // propagate as "needs upstream was skipped".
        $cmd = sprintf(
            '%s flow qa --files=%s/Other.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcOther,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertArrayHasKey('upstream', $byName);
        $this->assertArrayHasKey('downstream', $byName);

        $this->assertTrue($byName['upstream']['skipped'], 'upstream must be admission-skipped');
        $this->assertSame(
            'no files in the change set match its only-files rule',
            $byName['upstream']['skipReason']
        );

        $this->assertTrue(
            $byName['downstream']['skipped'],
            'downstream must propagate the skip via needs (BUG-19)'
        );
        $this->assertSame(
            'needs upstream was skipped',
            $byName['downstream']['skipReason'],
            'downstream skipReason must follow the "needs X was skipped" wording'
        );
    }

    /**
     * All the reasons a job does not run, in one flow: a rule, a need that did
     * not run, one that failed — directly or further up — and fail-fast. Whatever
     * runs the flow runs the same jobs and gives the same reasons.
     *
     * @test
     * @dataProvider commandsThatRunTheFlow
     */
    public function phar_runs_what_it_can_and_says_why_the_rest_did_not_run(string $command): void
    {
        $job = static function (string $name, int $exitCode = 0): array {
            return ['type' => 'custom', 'script' => "echo $name >> ran; exit $exitCode"];
        };
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => [['flow' => 'qa', 'execution' => 'fast']]])
            ->setV3GlobalOptions(['fail-fast' => true])
            ->addV3Flow('qa', [
                ['job' => 'front', 'only-files' => ['resources/**']],
                ['job' => 'front_tests', 'needs' => ['front']],
                'tolerated',
                ['job' => 'after_tolerated', 'needs' => ['tolerated']],
                'broken',
                ['job' => 'after_broken', 'needs' => ['broken']],
                ['job' => 'at_the_end', 'needs' => ['after_broken']],
                'unrelated',
            ])
            ->setV3Jobs([
                'front'           => $job('front'),
                'front_tests'     => $job('front_tests'),
                'tolerated'       => $job('tolerated', 3) + ['ignore-errors-on-exit' => true],
                'after_tolerated' => $job('after_tolerated'),
                'broken'          => $job('broken', 1),
                'after_broken'    => $job('after_broken'),
                'at_the_end'      => $job('at_the_end'),
                'unrelated'       => $job('unrelated'),
            ]);
        $binary = $this->repositoryWithTheConfiguration();
        mkdir('src');
        touch('src/New.php');
        shell_exec('git add src');

        exec("$binary $command 2>&1", $output, $exitCode);

        preg_match_all('/^ *⏩ (\S+) \((.+)\)$/m', implode("\n", $output), $skipped);
        $this->assertSame(1, $exitCode);
        $this->assertSame(['tolerated', 'after_tolerated', 'broken'], file('ran', FILE_IGNORE_NEW_LINES));
        $this->assertSame([
            'front'        => 'no files in the change set match its only-files rule',
            'front_tests'  => 'needs front was skipped',
            'after_broken' => 'needs broken failed',
            'at_the_end'   => 'needs broken failed',
            'unrelated'    => 'skipped by fail-fast',
        ], array_combine($skipped[1], $skipped[2]));
    }

    /** factors-flow-entries.md §3 */
    public function commandsThatRunTheFlow(): array
    {
        return [
            'flow'                             => ['flow qa --fast'],
            // The memory sampler takes the run through the parallel loop, here with one slot.
            'flow, through the parallel loop'  => ['flow qa --fast --stats'],
            'flows'                            => ['flows qa --fast'],
            'hook'                             => ['hook:run pre-commit'],
        ];
    }

    // ─── BUG · `flows` must honour flow-entry attrs like `flow` ──────
    // The `flows` command flattened the merged jobs to plain strings, losing
    // needs / only-files / exclude-files + the dependency graph. These pin the
    // fix end-to-end against the compiled `.phar`.

    /**
     * `flows qa` must propagate a `needs` skip when the upstream fails, exactly
     * like `flow qa`. Before the fix the dependency graph was never built for
     * `flows`, so `downstream` ran despite its failed dependency.
     *
     * @test
     */
    public function phar_flows_command_propagates_needs_when_upstream_fails(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa' => [
                    'jobs' => [
                        'upstream',
                        ['job' => 'downstream', 'needs' => ['upstream']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'upstream'   => ['type' => 'custom', 'script' => 'exit 1'],
                'downstream' => ['type' => 'custom', 'script' => 'echo never'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flows qa --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode, 'the run fails because upstream fails');
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertFalse($byName['upstream']['success'], 'upstream must fail');
        $this->assertTrue(
            $byName['downstream']['skipped'],
            '`flows` must skip downstream via needs (the dependency graph reached the executor)'
        );
        $this->assertSame('needs upstream failed', $byName['downstream']['skipReason']);
        $this->assertSame(['upstream'], $byName['downstream']['needs'], '`needs` must be emitted in JSON v2');
    }

    /**
     * `flows qa` must skip a job whose `exclude-files` filters every file in
     * the change set, exactly like `flow qa`. Before the fix the admission rule
     * was lost and the job fell through to plain mode filtering.
     *
     * @test
     */
    public function phar_flows_command_skips_job_by_exclude_files(): void
    {
        $tests = self::TESTS_PATH;
        $srcFoo = "$tests/src/foo";
        @mkdir($srcFoo, 0777, true);
        file_put_contents("$srcFoo/Skip.php", "<?php\n");

        $this->configurationFileBuilder
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'lint_foo', 'exclude-files' => ['**/Skip.php']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'lint_foo' => ['type' => 'custom', 'script' => 'true', 'paths' => [$srcFoo], 'accelerable' => true],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flows qa --files=%s/Skip.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $srcFoo,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertTrue(
            $byName['lint_foo']['skipped'],
            '`flows` must skip lint_foo by exclude-files (admission rule preserved)'
        );
        $this->assertSame(
            'every file in the change set is filtered by its exclude-files rule',
            $byName['lint_foo']['skipReason']
        );
    }

    /**
     * Multi-flow run: `needs` must propagate across the merged union of two
     * flows. `compile` (flow build) fails ⇒ `pkg` (also flow build, but merged
     * alongside flow qa) is skipped. Guards the multi-flow path end-to-end in
     * the `.phar`, which the single-flow release tests above do not exercise.
     *
     * @test
     */
    public function phar_flows_command_propagates_needs_in_multi_flow_run(): void
    {
        $this->configurationFileBuilder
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
            ])
            ->setV3Jobs([
                'compile' => ['type' => 'custom', 'script' => 'exit 1'],
                'pkg'     => ['type' => 'custom', 'script' => 'echo pkg'],
                'prep'    => ['type' => 'custom', 'script' => 'echo prep'],
                'tests'   => ['type' => 'custom', 'script' => 'echo tests'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flows build qa --format=json --config=%s 2>/dev/null',
            $this->alfil,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame(['build', 'qa'], $decoded['flows']);

        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertFalse($byName['compile']['success']);
        $this->assertTrue(
            $byName['pkg']['skipped'],
            '`flows build qa` must propagate the cross-union needs skip'
        );
        $this->assertSame('needs compile failed', $byName['pkg']['skipReason']);
        $this->assertSame(['compile'], $byName['pkg']['needs']);
        $this->assertFalse($byName['tests']['skipped'], 'tests runs — prep passed');
    }

    // ─── BUG-48 · a `needs` left out by --only-jobs / --exclude-jobs ──

    public function needsLeftOutProvider(): array
    {
        return [
            '--only-jobs without the dependency' => ['--only-jobs=b', "Job 'b' runs without 'a': excluded by --only-jobs."],
            '--exclude-jobs with the dependency' => ['--exclude-jobs=a', "Job 'b' runs without 'a': excluded by --exclude-jobs."],
        ];
    }

    /**
     * The reported case: `--stats` sends the run down the parallel path, which
     * waited for ever for the job the filter took out (100 % CPU, no output).
     * The limit of 30 seconds turns that hang into exit 124 instead of a stuck
     * suite.
     *
     * @test
     * @dataProvider needsLeftOutProvider
     */
    public function phar_runs_a_job_whose_needs_a_filter_left_out(string $filter, string $warning): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['a', ['job' => 'b', 'needs' => ['a']]]]])
            ->setV3Jobs([
                'a' => ['type' => 'custom', 'script' => 'true'],
                'b' => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $base = [$this->alfil, 'flow', 'qa', $filter, '--format=json', "--config=$this->configPath"];
        [$exitCode, $stdout] = $this->runWithin30Seconds(array_merge($base, ['--stats']));
        [$dryExitCode, $dryStdout] = $this->runWithin30Seconds(array_merge($base, ['--dry-run']));

        $this->assertNotSame(124, $exitCode, 'The run must end, not wait for the job the filter left out');
        $this->assertSame(0, $exitCode);
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded);
        $byName = $this->indexJobs($decoded['jobs']);
        $this->assertSame(['b'], array_keys($byName));
        $this->assertTrue($byName['b']['success']);
        $this->assertSame(['a'], $byName['b']['needs'], 'The report keeps the declared needs');
        $this->assertContains($warning, $decoded['warnings']);

        $this->assertSame(0, $dryExitCode);
        $dryRun = json_decode($dryStdout, true);
        $this->assertIsArray($dryRun);
        $this->assertContains($warning, $dryRun['warnings'], '--dry-run tells it before running');
    }

    /**
     * A throwaway repository with nothing but the configuration of the builder, committed.
     *
     * @return string the binary, which the change of directory leaves out of reach by its relative path
     */
    private function repositoryWithTheConfiguration(): string
    {
        $binary = (string) realpath($this->alfil);
        $this->setUpGitSandbox();
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());
        shell_exec('git add alfil.php && git commit --quiet -m config');

        return $binary;
    }

    /**
     * The limit is PHP's: the `timeout` of coreutils is not in macOS, where
     * the shell answered 127 before the binary ran.
     *
     * @param string[] $command
     * @return array{0: int|null, 1: string} exit code (124 when the run had to be stopped) and stdout
     */
    private function runWithin30Seconds(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(30);
        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            return [124, ''];
        }

        return [$process->getExitCode(), $process->getOutput()];
    }

    /**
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
}
