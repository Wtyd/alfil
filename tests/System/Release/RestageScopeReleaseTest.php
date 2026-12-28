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

        $config = <<<'PHP'
<?php
return [
    'flows' => ['fix' => ['jobs' => ['formatter']]],
    'jobs' => [
        'formatter' => [
            'type'     => 'custom',
            'script'   => "printf '<?php\n// after\n' > Fixable.php",
            're-stage' => true,
        ],
    ],
];
PHP;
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
        file_put_contents('githooks.php', "<?php\nreturn " . var_export([
            'flows' => ['fix' => ['jobs' => ['phpcbf_src']]],
            'jobs'  => [
                'phpcbf_src' => [
                    'type' => 'phpcbf', 'executable-path' => './fake-phpcbf', 'standard' => 'PSR12', 'paths' => ['Fixable.php'],
                ],
            ],
        ], true) . ";\n");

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
        file_put_contents('githooks.php', "<?php\nreturn " . var_export([
            'flows' => ['fix' => ['jobs' => ['phpcbf_src']]],
            'jobs'  => ['phpcbf_src' => ['type' => 'phpcbf', 'executable-path' => './fake-phpcbf', 'paths' => ['.']]],
        ], true) . ";\n");

        exec("$this->binary flow fix --format=json --config=githooks.php 2>/dev/null", $output, $code);
        $job = json_decode(implode("\n", $output), true)['jobs'][0];

        $this->assertSame(
            [1, false, false, $exitCode, "$says\n"],
            [$code, $job['success'], $job['fixApplied'], $job['exitCode'], $job['output']]
        );
    }
}
