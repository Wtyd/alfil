<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * 3.7 — the auto re-stage that follows a fix must cover the files the job
 * rewrote, not the whole index. `git add` was run over every staged path, so a
 * fixer sweeping through a pre-commit hook also committed edits the author had
 * deliberately left unstaged in unrelated files.
 *
 * Required as @group release because the re-stage runs inside the distributed
 * binary during a real hook: only the compiled `.phar` proves the scope is the
 * one shipped.
 *
 * Runs in a throwaway git repo under /tmp (GitSandboxTrait) — the project's own
 * working tree is never touched, which is why this carries no `@group git`:
 * that tag is for the tests that do touch it, and `phpunit.xml` excludes it.
 * Carrying both tags kept the class out of every run there is — `--group X`
 * lifts the exclusion of X and of nothing else, and the release pipeline runs
 * `--group release`.
 *
 * @group release
 */
class RestageScopeReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $binary;

    protected function setUp(): void
    {
        parent::setUp();

        // Absolute, because the sandbox changes the working directory.
        $this->binary = (string) realpath($this->alfil);

        $this->setUpGitSandbox();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /** @test */
    public function a_restaging_job_leaves_untouched_files_out_of_the_index(): void
    {
        file_put_contents('Fixable.php', "<?php\n// before\n");
        file_put_contents('Bystander.php', "<?php\n// staged version\n");
        shell_exec('git add Fixable.php Bystander.php');

        // The author keeps editing the bystander but does not stage that edit.
        file_put_contents('Bystander.php', "<?php\n// staged version\n// NOT meant for this commit\n");

        $config = $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('fix', ['formatter'])
            ->addV3Job('formatter', 'custom', [
                'script' => "printf '<?php\n// after\n' > Fixable.php",
                're-stage' => true,
            ])
            ->buildPhp();
        file_put_contents('githooks.php', $config);

        exec("$this->binary flow fix --config=githooks.php 2>&1", $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));

        // The fixer's own change reached the index...
        $this->assertStringContainsString('// after', (string) shell_exec('git show :Fixable.php'));

        // ...and the untouched file kept the edit its author never staged.
        $this->assertStringNotContainsString(
            '// NOT meant for this commit',
            (string) shell_exec('git show :Bystander.php'),
            'A file the job never modified must not be re-staged'
        );
        $this->assertStringContainsString(
            'Bystander.php',
            trim((string) shell_exec('git diff --name-only'))
        );
    }

    /**
     * The usual pair: a checker that needs the fixer. The fixer that exits 1
     * because it has fixed something, or 2 because it leaves what it cannot fix,
     * has not failed: the checker runs, and it judges what the commit takes.
     *
     * @test
     * @dataProvider fixersWithAChecker
     *
     * @param string $case report of phpcbf (tests/Unit/Jobs/fixtures/phpcbf) and the exit code it was measured with
     */
    public function the_checker_that_needs_the_fixer_judges_what_the_commit_takes(
        string $case,
        int $fixerExitCode,
        string $leftByTheFixer,
        bool $commits
    ): void {
        $report = dirname(__DIR__, 2) . "/Unit/Jobs/fixtures/phpcbf/$case.txt";
        $this->assertFileExists($report);
        file_put_contents('Fixable.php', "<?php\n// before\n");
        file_put_contents('fixed.php', $leftByTheFixer);
        file_put_contents('fixer', "#!/bin/sh\ncp fixed.php Fixable.php\ncat '$report'\nexit $fixerExitCode\n");
        file_put_contents('checker', "#!/bin/sh\ncp Fixable.php checked.php\n! grep -q unfixable Fixable.php\n");
        chmod('fixer', 0755);
        chmod('checker', 0755);
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => $this->binary, 'pre-commit' => ['qa']])
            ->setV3GlobalOptions(['processes' => 2])
            ->addV3Flow('qa', ['phpcbf_src', ['job' => 'phpcs_src', 'needs' => ['phpcbf_src']]])
            ->addV3Job('phpcbf_src', 'phpcbf', ['executable-path' => './fixer', 'paths' => ['Fixable.php']])
            ->addV3Job('phpcs_src', 'phpcs', ['executable-path' => './checker', 'paths' => ['Fixable.php']]);
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());

        exec("'$this->binary' hook 2>&1 && git add Fixable.php && git commit -m change 2>&1", $output);

        $this->assertSame(
            [$leftByTheFixer, $leftByTheFixer, $commits ? 'change' : 'initial'],
            [
                @file_get_contents('checked.php'),
                shell_exec('git show :Fixable.php'),
                trim((string) shell_exec('git log -1 --format=%s')),
            ],
            implode("\n", $output)
        );
    }

    /**
     * factors-flow-entries.md §4
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: bool}>
     */
    public function fixersWithAChecker(): array
    {
        $clean = "<?php\n// after\n";
        $notClean = "<?php\n// after\n// unfixable\n";

        return [
            'PHPCS 3, everything fixed'        => ['3-fixed', 1, $clean, true],
            'PHPCS 4, everything fixed'        => ['4-fixed', 0, $clean, true],
            'PHPCS 3, non-fixable errors left' => ['3-fixed_nonfix', 1, $notClean, false],
            'PHPCS 4, non-fixable errors left' => ['4-fixed_nonfix', 2, $notClean, false],
        ];
    }

    /**
     * Git gives the hook a temporary index: the fix has to be staged there.
     *
     * @test
     * @dataProvider commitsWithATemporaryIndex
     */
    public function the_fix_gets_into_a_commit_that_brings_its_own_index(string $changes, string $commit): void
    {
        // Whoever runs this may sign their commits or have hooks of their own.
        $isolated = 'export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1; git config commit.gpgsign false; ';
        file_put_contents('fix.sh', "for f in \"\$@\"; do sed 's/before/after/' \"\$f\" > fixed.tmp && cat fixed.tmp > \"\$f\"; done\n");
        file_put_contents('A.php', "<?php\n");
        file_put_contents('B.php', "<?php\n");
        file_put_contents('.gitignore', ".alfil/\nfixed.tmp\n");
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => $this->binary, 'pre-commit' => [['flow' => 'fix', 'execution' => 'fast']]])
            ->addV3Flow('fix', ['formatter'])
            ->addV3Job('formatter', 'custom', [
                'script'      => 'sh fix.sh',
                'paths'       => ['A.php', 'B.php'],
                'accelerable' => true,
                're-stage'    => true,
            ]);
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());

        exec(
            "$isolated '$this->binary' hook 2>&1 && git add . && git commit --quiet --no-verify -m base && $changes && $commit 2>&1",
            $output,
            $exitCode
        );

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(
            ["<?php\n// after\n", "<?php\n// after\n", ''],
            [shell_exec('git show HEAD:A.php'), shell_exec('git show HEAD:B.php'), (string) shell_exec('git status --porcelain')]
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function commitsWithATemporaryIndex(): array
    {
        $edited = 'echo "// before" >> A.php && echo "// before" >> B.php';

        return [
            'git commit -a'        => [$edited, 'git commit --quiet -a -m change'],
            'git commit -i <file>' => ["$edited && git add A.php", 'git commit --quiet -m change -i B.php'],
        ];
    }

    /** @return array<string, array{0: int}> */
    public function phpcs4ExitCodes(): array
    {
        return [
            'PHPCS 4, everything fixed'         => [0],
            'PHPCS 4, non-fixable errors left'  => [2],
        ];
    }

    /**
     * @test
     * @dataProvider phpcs4ExitCodes
     * BUG-50 — PHPCS 4 changed phpcbf's exit code into a bitmask of what is
     * left (0 nothing, 2 non-fixable). Up to 4.1 only exit 1 counted as a fix:
     * the fixed file stayed out of the commit, and with non-fixable errors left
     * the job was KO besides. A phpcbf that prints what phpcbf 4.0.4 prints
     * stands in for it.
     */
    public function phpcbf_of_phpcs_4_restages_what_it_fixed(int $exitCode): void
    {
        file_put_contents('Fixable.php', "<?php\n// before\n");
        shell_exec('git add Fixable.php');
        file_put_contents('fake-phpcbf', "#!/bin/sh\n"
            . "printf '<?php\\n// after\\n' > Fixable.php\n"
            . "printf '\\nPHPCBF RESULT SUMMARY\\n------\\nFILE  FIXED  REMAINING\\n------\\n"
            . "Fixable.php  1      0\\n------\\nA TOTAL OF 1 ERROR WERE FIXED IN 1 FILE\\n------\\n'\n"
            . "exit $exitCode\n");
        chmod('fake-phpcbf', 0755);
        file_put_contents('githooks.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('fix', ['phpcbf_src'])
            ->addV3Job('phpcbf_src', 'phpcbf', [
                'executable-path' => './fake-phpcbf',
                'standard' => 'PSR12',
                'paths' => ['Fixable.php'],
            ])
            ->buildPhp());

        exec("$this->binary flow fix --format=json --config=githooks.php 2>/dev/null", $output, $code);
        $decoded = json_decode(implode("\n", $output), true);

        $this->assertIsArray($decoded, implode("\n", $output));
        $this->assertTrue($decoded['jobs'][0]['success'], 'Fixed, with at most non-fixable errors left: OK as with PHPCS 3');
        $this->assertTrue($decoded['jobs'][0]['fixApplied']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('// after', (string) shell_exec('git show :Fixable.php'), 'The fix reached the index');
    }

    /** @return array<string, array{0: string, 1: int}> */
    public function runsWithoutPhpcbf(): array
    {
        return [
            'make found no phpcbf'     => ['make: *** [Makefile:2: cbf] Error 127', 2],
            'the container is stopped' => ['Error response from daemon: container 4f1c is not running', 1],
        ];
    }

    /**
     * Factor table: tests/Unit/Execution/FlowExecutorPhpcbfVerdictTest.php.
     *
     * @test
     * @dataProvider runsWithoutPhpcbf
     */
    public function phpcbf_that_did_not_run_fails_its_job(string $says, int $exitCode): void
    {
        file_put_contents('fake-phpcbf', "#!/bin/sh\necho '$says' >&2\nexit $exitCode\n");
        chmod('fake-phpcbf', 0755);
        file_put_contents('githooks.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('fix', ['phpcbf_src'])
            ->addV3Job('phpcbf_src', 'phpcbf', ['executable-path' => './fake-phpcbf', 'paths' => ['.']])
            ->buildPhp());

        exec("$this->binary flow fix --format=json --config=githooks.php 2>/dev/null", $output, $code);
        $job = json_decode(implode("\n", $output), true)['jobs'][0];

        $this->assertSame(
            [1, false, false, $exitCode, "$says\n"],
            [$code, $job['success'], $job['fixApplied'], $job['exitCode'], $job['output']]
        );
    }
}
