<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release tests for the four execution modes (`full`, `fast`, `fast-branch`,
 * `fast-dirty`) and their mutual-exclusion contract with the file-listing
 * flags. Covers:
 *  - FEAT-13 `--fast-dirty` end-to-end against the compiled `.phar`.
 *  - FEAT-13 mutual exclusion of set-defining flags
 *    (`--fast`, `--fast-branch`, `--fast-dirty`, `--files`, `--files-from`).
 *  - FEAT-13 clean-worktree semantics (skip with literal `no changes to
 *    validate`, no fallback to `full`).
 *  - BUG-20 (3.4) per-key cascade of `fast-branch-fallback` when a flow
 *    declares its own `options:` block.
 *
 * @group release
 */
class ExecutionModesReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    /**
     * FEAT-13 — `--fast-dirty` end-to-end against the compiled `.phar`.
     *
     * Materialises a sandbox git repo inside TESTS_PATH, chdirs into it,
     * then invokes the `.phar` so my own uncommitted changes in html1 never
     * leak into the assertion.
     *
     * @test
     */
    public function phar_runs_flow_with_fast_dirty_mode(): void
    {
        $tests = self::TESTS_PATH;
        $sandbox = "$tests/sandbox-fast-dirty";
        $cwd = (string) getcwd();
        @mkdir($sandbox, 0777, true);
        @mkdir("$sandbox/src/AppA", 0777, true);
        @mkdir("$sandbox/src/AppB", 0777, true);

        chdir($sandbox);
        try {
            shell_exec('git init --quiet');
            shell_exec('git symbolic-ref HEAD refs/heads/main');
            shell_exec('git config user.email "v34-release@example.com"');
            shell_exec('git config user.name "V34 Release Test"');
            shell_exec('git config commit.gpgsign false');
            file_put_contents('src/AppA/Foo.php', "<?php\n");
            file_put_contents('src/AppB/Bar.php', "<?php\n");
            shell_exec('git add -A');
            shell_exec('git commit --quiet -m baseline');

            // Dirty only AppB → an entry restricted to AppA must skip,
            // confirming admission composes with --fast-dirty.
            file_put_contents('src/AppB/Bar.php', "<?php\n// dirty\n");

            $configFile = 'githooks.php';
            $config = [
                'flows' => [
                    'qa' => [
                        'jobs' => [
                            ['job' => 'lint_appA', 'only-files' => ['src/AppA/**']],
                            ['job' => 'lint_appB', 'only-files' => ['src/AppB/**']],
                        ],
                    ],
                ],
                'jobs' => [
                    'lint_appA' => ['type' => 'custom', 'script' => 'true', 'paths' => ['src/AppA'], 'accelerable' => true],
                    'lint_appB' => ['type' => 'custom', 'script' => 'true', 'paths' => ['src/AppB'], 'accelerable' => true],
                ],
            ];
            file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");

            $binary = $cwd . DIRECTORY_SEPARATOR . $this->alfil;

            passthru(
                sprintf(
                    '%s flow qa --fast-dirty --format=json --config=%s 2>/dev/null',
                    $binary,
                    $configFile
                ),
                $exitCode
            );

            $this->assertSame(0, $exitCode);
            $decoded = json_decode($this->getActualOutput(), true);
            $this->assertIsArray($decoded);
            $this->assertSame('fast-dirty', $decoded['executionMode']);
            $this->assertSame('cli', $decoded['effectiveOptions']['executionMode']['source']);

            $byName = $this->indexJobs($decoded['jobs']);
            $this->assertTrue($byName['lint_appA']['skipped'], 'AppA must skip — no dirty files match');
            $this->assertSame(
                'no files in the change set match its only-files rule',
                $byName['lint_appA']['skipReason']
            );
            $this->assertFalse($byName['lint_appB']['skipped'], 'AppB must run — Bar.php is dirty');
        } finally {
            chdir($cwd);
        }
    }

    /**
     * FEAT-13 — `--fast-dirty` and `--fast` together must be rejected with
     * the deterministic message emitted by AssertsExecutionModeFlagsExclusive.
     *
     * @test
     */
    public function phar_rejects_fast_dirty_combined_with_fast(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true', 'paths' => ['.']]]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --fast --fast-dirty --config=%s 2>&1',
            $this->alfil,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            '--fast-dirty and --fast are mutually exclusive',
            $this->getActualOutput()
        );
    }

    /**
     * FEAT-13 — `--fast-dirty` and `--files` together must be rejected with
     * the same mutual-exclusion message (the trait surfaces the first conflict
     * encountered, naming `--fast-dirty` first).
     *
     * @test
     */
    public function phar_rejects_fast_dirty_combined_with_files(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true', 'paths' => ['.']]]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            '%s flow qa --fast-dirty --files=foo.php --config=%s 2>&1',
            $this->alfil,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            '--fast-dirty and --files are mutually exclusive',
            $this->getActualOutput()
        );
    }

    /**
     * FEAT-13 — on a clean worktree `--fast-dirty` must NOT fall back to full.
     * Every accelerable job skips with the literal reason `no changes to
     * validate` and the flow exits 0. The sandbox commits the config too,
     * otherwise it appears as untracked and the worktree diff is non-empty.
     *
     * @test
     */
    public function phar_fast_dirty_on_clean_worktree_skips_with_no_changes_to_validate(): void
    {
        $tests = self::TESTS_PATH;
        $sandbox = "$tests/sandbox-fast-dirty-clean";
        $cwd = (string) getcwd();
        @mkdir("$sandbox/src", 0777, true);

        chdir($sandbox);
        try {
            shell_exec('git init --quiet');
            shell_exec('git symbolic-ref HEAD refs/heads/main');
            shell_exec('git config user.email "v34-release@example.com"');
            shell_exec('git config user.name "V34 Release Test"');
            shell_exec('git config commit.gpgsign false');
            file_put_contents('src/Clean.php', "<?php\n");
            $configFile = 'githooks.php';
            $config = [
                'flows' => [
                    'qa' => [
                        'jobs' => ['lint_src'],
                    ],
                ],
                'jobs' => [
                    'lint_src' => [
                        'type'        => 'custom',
                        'script'      => 'true',
                        'paths'       => ['src'],
                        'accelerable' => true,
                    ],
                ],
            ];
            file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");
            shell_exec('git add -A');
            shell_exec('git commit --quiet -m baseline');

            $binary = $cwd . DIRECTORY_SEPARATOR . $this->alfil;

            passthru(
                sprintf('%s flow qa --fast-dirty --format=json --config=%s 2>/dev/null', $binary, $configFile),
                $exitCode
            );

            $this->assertSame(0, $exitCode, 'clean worktree + fast-dirty must exit 0 (no fallback to full)');
            $decoded = json_decode($this->getActualOutput(), true);
            $this->assertIsArray($decoded);
            $this->assertSame('fast-dirty', $decoded['executionMode']);

            $byName = $this->indexJobs($decoded['jobs']);
            $this->assertTrue($byName['lint_src']['skipped'], 'accelerable job must skip on clean worktree');
            $this->assertSame('no changes to validate', $byName['lint_src']['skipReason']);
        } finally {
            chdir($cwd);
        }
    }

    /**
     * BUG-20 (3.4) — `fast-branch-fallback` declared at `flows.options` must
     * cascade per-key when the flow declares its own `options:` block. With
     * `main-branch` pointing at a nonexistent ref, the `--fast-branch` diff
     * fails and the fallback kicks in. Cascade broken → default `full` →
     * lint_src would run on declared paths; cascade OK → `fast` → lint_src
     * skips because there are no staged files in the sandbox.
     *
     * @test
     */
    public function phar_cascades_fast_branch_fallback_per_key_when_flow_declares_options(): void
    {
        $tests = self::TESTS_PATH;
        $sandbox = "$tests/sandbox-fbfallback";
        $cwd = (string) getcwd();
        @mkdir("$sandbox/src", 0777, true);

        chdir($sandbox);
        try {
            shell_exec('git init --quiet');
            shell_exec('git symbolic-ref HEAD refs/heads/feature-x');
            shell_exec('git config user.email "v34-release@example.com"');
            shell_exec('git config user.name "V34 Release Test"');
            shell_exec('git config commit.gpgsign false');
            file_put_contents('src/Clean.php', "<?php\n");
            shell_exec('git add -A');
            shell_exec('git commit --quiet -m baseline');

            $configFile = 'githooks.php';
            $config = [
                'flows' => [
                    'options' => [
                        'main-branch'          => 'no-such-branch-xyz',
                        'fast-branch-fallback' => 'fast',
                    ],
                    'qa' => [
                        'options' => ['fail-fast' => true],
                        'jobs'    => ['lint_src'],
                    ],
                ],
                'jobs' => [
                    'lint_src' => [
                        'type'        => 'custom',
                        'script'      => 'true',
                        'paths'       => ['src'],
                        'accelerable' => true,
                    ],
                ],
            ];
            file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");

            $binary = $cwd . DIRECTORY_SEPARATOR . $this->alfil;

            passthru(
                sprintf('%s flow qa --fast-branch --format=json --config=%s 2>/dev/null', $binary, $configFile),
                $exitCode
            );

            $this->assertSame(0, $exitCode);
            $decoded = json_decode($this->getActualOutput(), true);
            $this->assertIsArray($decoded);

            $byName = $this->indexJobs($decoded['jobs']);
            // Cascade OK → fallback to FAST kicks in → no staged files in the
            // sandbox → job skipped. Cascade broken (BUG-20 regression) →
            // default fallback "full" is used → job RUNS on its declared
            // paths (no skip).
            $this->assertTrue(
                $byName['lint_src']['skipped'],
                'fast-branch-fallback=fast must cascade per-key: with no staged files lint_src must skip'
            );
            $this->assertSame('no staged files match its paths', $byName['lint_src']['skipReason']);
        } finally {
            chdir($cwd);
        }
    }

    /**
     * BUG-30 — a meta-flow that declares `on` and is invoked alone must honour
     * it over the `.phar`: on a branch matching a `fast-branch` rule the
     * resolved executionMode is `fast-branch`, not the default `full`. The fix
     * drops the stray `isMetaFlow()` guard in
     * FlowsRunner::resolveBranchForSingleFlow(); without it embedded in the
     * bundled binary the meta-flow stays `full`. Covers AC-001/AC-006.
     *
     * @test
     */
    public function phar_honors_on_declared_on_a_meta_flow_invoked_alone(): void
    {
        $tests = self::TESTS_PATH;
        $sandbox = "$tests/sandbox-metaflow-on";
        $cwd = (string) getcwd();
        @mkdir("$sandbox/src", 0777, true);

        chdir($sandbox);
        try {
            shell_exec('git init --quiet');
            shell_exec('git symbolic-ref HEAD refs/heads/feature-x');
            shell_exec('git config user.email "bug30-release@example.com"');
            shell_exec('git config user.name "BUG30 Release Test"');
            shell_exec('git config commit.gpgsign false');
            file_put_contents('src/Clean.php', "<?php\n");
            shell_exec('git add -A');
            shell_exec('git commit --quiet -m baseline');

            $configFile = 'githooks.php';
            $config = [
                'flows' => [
                    'qa' => ['jobs' => ['lint_src']],
                    'ci' => [
                        'flows' => ['qa'],
                        'on'    => ['feature-*' => ['execution' => 'fast-branch'], '*' => ['execution' => 'full']],
                    ],
                ],
                'jobs' => [
                    'lint_src' => ['type' => 'custom', 'script' => 'true', 'paths' => ['src']],
                ],
            ];
            file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");

            $binary = $cwd . DIRECTORY_SEPARATOR . $this->alfil;

            // --branch=feature-x is mandatory here: BranchResolver puts the CI
            // env vars (GITHUB_REF_NAME, CI_COMMIT_REF_NAME, …) ahead of the git
            // working dir, so on a CI runner the ambient branch (e.g. rc-3.6.0)
            // would shadow the sandbox's `feature-x` and the `on` rule would fall
            // through to `*` → full. The flag forces the resolution (cascade
            // step 1) so the test is deterministic locally and in CI alike, while
            // still exercising the BUG-30 fix (meta-flow honouring `on` at all).
            passthru(
                sprintf('%s flows ci --branch=feature-x --dry-run --format=json --config=%s 2>/dev/null', $binary, $configFile),
                $exitCode
            );

            $this->assertSame(0, $exitCode);
            $decoded = json_decode($this->getActualOutput(), true);
            $this->assertIsArray($decoded);
            $this->assertSame(
                'fast-branch',
                $decoded['executionMode'],
                'BUG-30: a meta-flow invoked alone must honour its `on` (was silently ignored → full)'
            );
        } finally {
            chdir($cwd);
            shell_exec('rm -rf ' . escapeshellarg($sandbox));
        }
    }

    /**
     * BUG-38 — `githooks job` in fast mode must skip the job exactly like
     * `flow` does, instead of running it over its original paths: with an
     * empty staged set, and with a staged set that misses the job's paths.
     *
     * @test
     * @dataProvider jobFastSkipCases
     *
     * @param string[] $stagedFiles
     */
    public function phar_job_in_fast_mode_skips_like_flow(array $stagedFiles, string $expectedReason): void
    {
        $tests = self::TESTS_PATH;
        $sandbox = "$tests/sandbox-job-fast-skip";
        $cwd = (string) getcwd();
        @mkdir("$sandbox/tests", 0777, true);
        @mkdir("$sandbox/src", 0777, true);

        chdir($sandbox);
        try {
            shell_exec('git init --quiet');
            shell_exec('git symbolic-ref HEAD refs/heads/main');
            shell_exec('git config user.email "bug38-release@example.com"');
            shell_exec('git config user.name "BUG-38 Release Test"');
            shell_exec('git config commit.gpgsign false');
            file_put_contents('tests/ATest.php', "<?php\n");
            $configFile = 'githooks.php';
            $config = [
                'flows' => ['solo' => ['jobs' => ['tests_check']]],
                'jobs'  => [
                    'tests_check' => ['type' => 'custom', 'script' => 'true', 'paths' => ['tests'], 'accelerable' => true],
                ],
            ];
            file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");
            shell_exec('git add -A');
            shell_exec('git commit --quiet -m baseline');
            foreach ($stagedFiles as $file) {
                file_put_contents($file, "<?php\n");
                shell_exec('git add ' . escapeshellarg($file));
            }

            $binary = $cwd . DIRECTORY_SEPARATOR . $this->alfil;

            passthru(
                sprintf('%s job tests_check --fast --format=json --config=%s 2>/dev/null', $binary, $configFile),
                $exitCode
            );

            $this->assertSame(0, $exitCode);
            $decoded = json_decode($this->getActualOutput(), true);
            $this->assertIsArray($decoded);
            $byName = $this->indexJobs($decoded['jobs']);
            $this->assertTrue($byName['tests_check']['skipped'], 'job must skip, not run over tests/');
            $this->assertSame($expectedReason, $byName['tests_check']['skipReason']);
        } finally {
            chdir($cwd);
            shell_exec('rm -rf ' . escapeshellarg($sandbox));
        }
    }

    /**
     * @return array<string, array{0: string[], 1: string}>
     */
    public function jobFastSkipCases(): array
    {
        return [
            'empty staged set'        => [[], 'no changes to validate'],
            'staged set misses paths' => [['src/X.php'], 'no staged files match its paths'],
        ];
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

    /**
     * 4.2 — in the clone a CI runner leaves (one branch, one commit) the main
     * branch is not there and neither is the history that leads to it. The
     * rescue fetched one commit of it, which is never enough, and every run
     * fell back to the whole code base.
     *
     * @test
     */
    public function phar_fast_branch_analyses_only_the_branch_in_a_shallow_clone(): void
    {
        $cwd = (string) getcwd();
        $binary = "$cwd/$this->alfil";
        $root = sys_get_temp_dir() . '/alfil-shallow-' . getmypid();
        $git = 'git -c user.name=t -c user.email=t@t';
        mkdir($root);

        try {
            chdir($root);
            shell_exec(
                "git init --quiet origin && cd origin && git symbolic-ref HEAD refs/heads/main"
                . " && touch base.php && git add -A && $git commit --quiet -m base"
                . " && git checkout --quiet -b feature && touch feature.php && git add -A && $git commit --quiet -m feature"
                . " && git checkout --quiet main"
                . " && for i in 1 2 3; do echo \$i > base.php; $git commit --quiet -am \$i; done"
                . " && cd .. && git clone --quiet --depth=1 --branch feature file://$root/origin clone 2>&1"
            );
            chdir("$root/clone");
            file_put_contents('alfil.php', "<?php\nreturn " . var_export([
                'flows' => ['options' => ['main-branch' => 'main'], 'qa' => ['jobs' => ['lint']]],
                'jobs'  => ['lint' => ['type' => 'custom', 'script' => 'true', 'paths' => ['.'], 'accelerable' => true]],
            ], true) . ';');

            $stdout = [];
            exec("$binary flow qa --fast-branch --format=json 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertSame(['feature.php'], $decoded['jobs'][0]['paths']);
        } finally {
            chdir($cwd);
            shell_exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function branchLengthAtTheLimitProvider(): array
    {
        return [
            'the last commit fetched: only the branch is analysed' => [1249, ['feature.php'], []],
            'one commit beyond: it falls back and says why'        => [
                1250,
                ['.'],
                ['fast-branch: no common ancestor with origin/main (not in the last 1250 commits of each branch). Running full.'],
            ],
        ];
    }

    /**
     * 4.2 — in a shallow clone the history is fetched in steps, up to 1250
     * commits of each branch. A git that deepens every cut of the clone with
     * each fetch (2.39) went twice as far along the branch, so where the run
     * gave up depended on the git of the machine. On both sides of the limit,
     * which also takes the three steps on whatever git runs this.
     *
     * @test
     * @dataProvider branchLengthAtTheLimitProvider
     *
     * @param string[] $paths
     * @param string[] $warnings
     */
    public function phar_fast_branch_looks_1250_commits_back_along_the_branch(int $branchLength, array $paths, array $warnings): void
    {
        $cwd = (string) getcwd();
        $binary = "$cwd/$this->alfil";
        $root = sys_get_temp_dir() . '/alfil-shallow-limit-' . getmypid();
        mkdir($root);
        $commit = function (string $branch, int $mark, ?int $parent, string $file = ''): string {
            return "commit refs/heads/$branch\nmark :$mark\ncommitter t <t@t> " . (1700000000 + $mark) . " +0000\ndata 1\nm\n"
                . ($parent === null ? '' : "from :$parent\n")
                . ($file === '' ? '' : "M 100644 inline $file\ndata 1\nx\n") . "\n";
        };
        // The branch: one commit that adds a file, then empty ones up to its length.
        $stream = $commit('main', 1, null, 'base.php') . $commit('feature', 2, 1, 'feature.php');
        for ($mark = 3; $mark <= $branchLength + 1; $mark++) {
            $stream .= $commit('feature', $mark, $mark - 1);
        }
        $stream .= $commit('main', $mark, 1, 'main.php');

        try {
            chdir($root);
            file_put_contents('stream', $stream);
            shell_exec(
                'git init --quiet --bare origin && git -C origin fast-import --quiet < stream 2>&1'
                . " && git clone --quiet --depth=1 --branch feature file://$root/origin clone 2>&1"
            );
            chdir("$root/clone");
            file_put_contents('alfil.php', "<?php\nreturn " . var_export([
                'flows' => ['options' => ['main-branch' => 'main'], 'qa' => ['jobs' => ['lint']]],
                'jobs'  => ['lint' => ['type' => 'custom', 'script' => 'true', 'paths' => ['.'], 'accelerable' => true]],
            ], true) . ';');

            $stdout = [];
            exec("$binary flow qa --fast-branch --format=json 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertSame([$paths, $warnings], [$decoded['jobs'][0]['paths'], $decoded['warnings'] ?? []]);
        } finally {
            chdir($cwd);
            shell_exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /**
     * BUG-53 — when the common commit cannot be found the run falls back to
     * `fast-branch-fallback`. Up to 4.1 nothing said so: every job ran in full
     * and neither stderr nor the JSON report said why. The run now says it
     * once, whatever the number and the kind of the jobs, and in a hook too.
     *
     * @test
     */
    public function phar_fast_branch_says_once_why_it_falls_back(): void
    {
        $cwd = (string) getcwd();
        $binary = "$cwd/$this->alfil";
        $root = sys_get_temp_dir() . '/alfil-fallback-' . getmypid();
        $git = 'git -c user.name=t -c user.email=t@t';
        mkdir($root);

        try {
            chdir($root);
            shell_exec(
                "git init --quiet origin && cd origin && git symbolic-ref HEAD refs/heads/main"
                . " && touch base.php && git add -A && $git commit --quiet -m base"
                . " && git checkout --quiet -b feature && touch feature.php && git add -A && $git commit --quiet -m feature"
                . " && cd .. && git clone --quiet --depth=1 --branch feature file://$root/origin clone 2>&1"
                . " && cd clone && git remote remove origin"
            );
            chdir("$root/clone");
            $job = ['type' => 'custom', 'script' => 'true', 'paths' => ['.'], 'accelerable' => true];
            file_put_contents('alfil.php', "<?php\nreturn " . var_export([
                'hooks' => [
                    'pre-push' => [
                        ['flow' => 'qa', 'execution' => 'fast-branch'],
                        ['job' => 'suite', 'execution' => 'fast-branch'],
                    ],
                ],
                'flows' => [
                    'options' => ['main-branch' => 'main'],
                    'qa'      => ['jobs' => ['lint_a', 'lint_b']],
                    'tests'   => ['jobs' => ['suite']],
                ],
                'jobs'  => ['lint_a' => $job, 'lint_b' => $job, 'suite' => ['type' => 'custom', 'script' => 'true']],
            ], true) . ';');
            $expected = 'fast-branch: no common ancestor with origin/main (could not fetch main from origin). Running full.';

            $stdout = [];
            exec("$binary flow qa --fast-branch --format=json 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertIsArray($decoded, implode("\n", $stdout));
            $this->assertSame(['.'], $decoded['jobs'][0]['paths'], 'The fallback is full: the job keeps its paths');
            $this->assertSame([$expected], $decoded['warnings']);

            foreach (['flow qa --fast-branch', 'flow tests --fast-branch', 'hook:run pre-push'] as $command) {
                $stderr = (string) shell_exec("$binary $command 2>&1 >/dev/null");
                $this->assertSame(1, substr_count($stderr, $expected), "$command: $stderr");
            }
        } finally {
            chdir($cwd);
            shell_exec('rm -rf ' . escapeshellarg($root));
        }
    }
}
