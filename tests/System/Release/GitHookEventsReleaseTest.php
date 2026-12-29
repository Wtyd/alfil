<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * The hooks `alfil hook` installs, fired by git: what it hands them, and what
 * it does with their exit code. The rest of the suite calls `hook:run`, or the
 * installed script, by hand.
 *
 * In a throwaway git repository (GitSandboxTrait). Not tagged `@group git`,
 * which would take the class out of the release pipeline.
 *
 * Factor table: tests/System/Release/factors-git-events.md
 *
 * @group release
 */
class GitHookEventsReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private const VALID = 'feat: add a thing';
    private const INVALID = 'Add stuff.';

    /** What the installed scripts call: it notes its arguments down and hands them to the binary. */
    private string $command;

    protected function setUp(): void
    {
        parent::setUp();

        // Absolute, because the sandbox changes the working directory.
        $binary = (string) realpath($this->alfil);

        $this->setUpGitSandbox();

        $this->command = "$this->sandboxDir/noted-alfil";
        file_put_contents(
            $this->command,
            "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '$this->sandboxDir/arguments.txt'\nexec '$binary' \"\$@\"\n"
        );
        chmod($this->command, 0755);
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider operations
     *
     * An event that comes after the operation runs its job too, but what it
     * would stop is already done: its failure is only shown.
     *
     * @param string[] $arguments what git hands the hook, a path by its last part
     */
    public function git_stops_the_operation_only_when_a_job_that_runs_before_it_fails(
        string $event,
        string $operation,
        array $arguments,
        bool $jobPasses,
        bool $goesThrough
    ): void {
        $this->twoBranches();
        $this->install([$event => ['gate']]);
        $this->gate($jobPasses);
        $before = $this->head();

        [$exitCode, $output] = $this->git($operation);

        $this->assertSame(array_merge(['hook:run', $event], $arguments), $this->receivedArguments(), $output);
        $this->assertSame("run\n", file_get_contents('gate.log'), "the job must run, and once:\n$output");
        $this->assertSame(
            [$goesThrough, $goesThrough],
            [$exitCode === 0, $this->head() !== $before],
            "git must succeed and move HEAD, or neither:\n$output"
        );
        $this->assertSame($jobPasses ? 0 : 1, substr_count($output, 'the gate says no'), $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string[], 3: bool, 4: bool}>
     */
    public function operations(): array
    {
        $commit = 'commit --allow-empty -m "' . self::VALID . '"';
        $merge = 'merge --no-ff -m "' . self::VALID . '" side';
        $events = [
            // event                 operation, arguments, whether it comes before the operation
            'pre-commit'         => [$commit, [], true],
            'prepare-commit-msg' => [$commit, ['COMMIT_EDITMSG', 'message'], true],
            'pre-merge-commit'   => [$merge, [], true],
            'pre-rebase'         => ['rebase side', ['side'], true],
            'applypatch-msg'     => ['am side.patch', ['final-commit'], true],
            'post-commit'        => [$commit, [], false],
            'post-merge'         => [$merge, ['0'], false],
        ];

        $cases = [];
        foreach ($events as $event => [$operation, $arguments, $comesBefore]) {
            $cases["$event · the job passes"] = [$event, $operation, $arguments, true, true];
            $cases["$event · the job fails"] = [$event, $operation, $arguments, false, !$comesBefore];
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider messages
     *
     * git names the file that holds the message, and in a merge it is not
     * `.git/COMMIT_EDITMSG`: that one still has the message of the last commit,
     * which here deserves the opposite verdict.
     */
    public function commit_msg_judges_the_message_of_the_operation_that_fired_it(
        string $operation,
        string $lastMessage,
        string $subject,
        bool $accepted
    ): void {
        $this->twoBranches();
        $this->install(['commit-msg' => ['message']]);
        file_put_contents('.git/COMMIT_EDITMSG', "$lastMessage\n");
        $before = $this->subject();

        [$exitCode, $output] = $this->git($operation);

        $this->assertSame([$accepted, $accepted ? $subject : $before], [$exitCode === 0, $this->subject()], $output);
        $this->assertSame($accepted ? 0 : 1, substr_count($output, "Subject:   $subject"), $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public function messages(): array
    {
        [$valid, $invalid] = [self::VALID, self::INVALID];

        return [
            'commit · valid'                 => ["commit --allow-empty -m '$valid'", $invalid, $valid, true],
            'commit · invalid'               => ["commit --allow-empty -m '$invalid'", $valid, $invalid, false],
            'merge · valid'                  => ["merge --no-ff -m '$valid' side", $invalid, $valid, true],
            'merge · invalid'                => ["merge --no-ff -m '$invalid' side", $valid, $invalid, false],
            'merge · the message git writes' => ['merge --no-ff --no-edit side', $invalid, "Merge branch 'side'", true],
        ];
    }

    /**
     * @test
     * @dataProvider linkedCheckouts
     *
     * There `.git` is a file that points at the repository, which is somewhere
     * else: the hooks are installed from inside and guard what is committed
     * from inside, message included.
     */
    public function the_hooks_installed_in_a_worktree_or_a_submodule_guard_its_commits(string $checkOut): void
    {
        $this->shell($checkOut);
        chdir('checkout');
        $this->assertTrue(is_file('.git'), 'a checkout that holds its own repository proves nothing');
        $this->shell('git config user.email "test@test.com" && git config user.name "Test"');
        $this->install(['pre-commit' => ['gate'], 'commit-msg' => ['message']]);

        $this->gate(false);
        [, $gated] = $this->git("commit --allow-empty -m '" . self::VALID . "'");
        $afterTheGate = $this->subject();
        $this->gate(true);
        [, $rejected] = $this->git("commit --allow-empty -m '" . self::INVALID . "'");
        $afterTheMessage = $this->subject();
        [$exitCode, $accepted] = $this->git("commit --allow-empty -m '" . self::VALID . "'");

        $this->assertSame(
            ['initial', 'initial', self::VALID],
            [$afterTheGate, $afterTheMessage, $this->subject()],
            "$gated\n$rejected\n$accepted"
        );
        $this->assertStringContainsString('the gate says no', $gated);
        $this->assertStringContainsString('Subject:   ' . self::INVALID, $rejected);
        $this->assertSame(0, $exitCode, $accepted);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function linkedCheckouts(): array
    {
        return [
            'worktree'  => ['git worktree add --quiet -b topic checkout'],
            // git clones a submodule from a local path only when it is told to.
            'submodule' => [
                'git init --quiet library'
                . ' && git -C library -c user.email=test@test.com -c user.name=Test commit --allow-empty --quiet -m initial'
                . ' && git -c protocol.file.allow=always submodule --quiet add "$PWD/library" checkout',
            ],
        ];
    }

    /**
     * The current branch and `side`, with a commit each: there is something to
     * merge, something to rebase onto and, in `side.patch`, something to apply.
     */
    private function twoBranches(): void
    {
        file_put_contents('side.txt', "side\n");
        file_put_contents('main.txt', "main\n");
        $this->shell(
            'git switch --quiet -c side && git add side.txt && git commit --quiet -m "feat: add side"'
            . ' && git format-patch -1 --stdout > side.patch'
            . ' && git switch --quiet - && git add main.txt && git commit --quiet -m "feat: add main"'
        );
    }

    /**
     * @param array<string, string[]> $hooks
     */
    private function install(array $hooks): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => $this->command] + $hooks)
            ->addV3Job('gate', 'custom', ['script' => 'sh gate.sh'])
            ->addV3Job('message', 'commit-msg', ['preset' => 'conventional-commits']);
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());

        $this->shell("'$this->command' hook");
    }

    /** What the job `gate` does from now on. It leaves a line in `gate.log` each time it runs. */
    private function gate(bool $passes): void
    {
        file_put_contents('gate.log', '');
        file_put_contents('gate.sh', "echo run >> gate.log\n" . ($passes ? '' : "echo 'the gate says no'\nexit 1\n"));
    }

    /** Runs what the test needs to be there; it has to succeed. */
    private function shell(string $command): void
    {
        exec("($command) 2>&1", $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
    }

    /**
     * @return array{0: int, 1: string} exit code, and stdout and stderr together
     */
    private function git(string $operation): array
    {
        exec("git $operation 2>&1", $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    /**
     * @return string[] the arguments the last hook handed Alfil, a path by its last part
     */
    private function receivedArguments(): array
    {
        return array_map('basename', (array) file("$this->sandboxDir/arguments.txt", FILE_IGNORE_NEW_LINES));
    }

    private function head(): string
    {
        return trim((string) shell_exec('git rev-parse HEAD'));
    }

    private function subject(): string
    {
        return trim((string) shell_exec('git log -1 --format=%s'));
    }
}
