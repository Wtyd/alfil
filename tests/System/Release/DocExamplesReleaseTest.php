<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;
use Tests\Utils\Traits\DocExampleTrait;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * The examples of the documentation that take the binary, a shell and git: the
 * hooks of the agents, the one of commit-msg and the move to `.alfil/`. They
 * run as they are written, in a throwaway git repository with the binary in
 * `vendor/bin`. The ones that are only configuration are in
 * tests/System/Docs/HookExamplesTest.php.
 *
 * Factor table: tests/System/Docs/factors-hook-examples.md
 *
 * @group release
 */
class DocExamplesReleaseTest extends ReleaseTestCase
{
    use DocExampleTrait;
    use GitSandboxTrait;

    private const AGENTS = 'how-to/ai-hooks.md';
    private const REASON = "## phpcs_src\nsrc/Broken.php";
    private const BEFORE_A_TOOL = 'A PreToolUse hook that runs the flow before every Bash command of the agent';
    private const DENIED = [
        'hookSpecificOutput' => [
            'hookEventName'            => 'PreToolUse',
            'permissionDecision'       => 'deny',
            'permissionDecisionReason' => self::REASON,
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Absolute, because the sandbox changes the working directory.
        $binary = (string) realpath($this->alfil);

        $this->setUpGitSandbox();

        mkdir('vendor/bin', 0755, true);
        copy($binary, 'vendor/bin/alfil');
        chmod('vendor/bin/alfil', 0755);
        file_put_contents('.gitignore', "/vendor/\n");
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider stopHooks
     *
     * The second stop comes from an agent that is already going on because of
     * the first; the third, once the file is fixed.
     *
     * @param array<string, mixed> $stop
     * @param array<string, mixed> $nextStop
     * @param array<string, string> $answer
     * @param array<string, string>|null $nextAnswer null when it lets the agent stop
     */
    public function the_stop_hook_of_an_agent_blocks_while_the_flow_fails(
        string $after,
        array $stop,
        array $nextStop,
        array $answer,
        ?array $nextAnswer
    ): void {
        $hook = $this->agentHook($after);
        $this->projectWith(['src/Broken.php']);

        $answers = [$this->fire($hook, $stop), $this->fire($hook, $nextStop)];
        file_put_contents('src/Broken.php', "<?php // fine\n");
        $answers[] = $this->fire($hook, $stop);

        $this->assertSame([[0, $answer, ''], [0, $nextAnswer, ''], [0, null, '']], $answers);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function stopHooks(): array
    {
        $stop = ['hook_event_name' => 'Stop', 'stop_hook_active' => false];
        $nextStop = ['hook_event_name' => 'Stop', 'stop_hook_active' => true];
        $block = ['decision' => 'block', 'reason' => self::REASON];
        $blocksOnce = [$stop, $nextStop, $block, null];
        $blocksEveryTime = [$stop, $nextStop, $block, $block];

        $hooks = [
            // text before the example => first stop, next stop, answer to each
            '## Configure the Claude Code stop hook' => $blocksEveryTime,
            '### Avoid blocking forever' => $blocksOnce,
            '### GitHub Copilot CLI' => $blocksOnce,
            '**GitHub Copilot CLI** — `.github/hooks/alfil.json`' => $blocksOnce,
            '**OpenAI Codex CLI** — `.codex/hooks.json`' => $blocksOnce,
            '**Gemini CLI** — `.gemini/settings.json`' => [
                ['hook_event_name' => 'AfterAgent', 'stop_hook_active' => false],
                ['hook_event_name' => 'AfterAgent', 'stop_hook_active' => true],
                ['decision' => 'deny', 'reason' => self::REASON],
                null,
            ],
            '**Cursor** — `.cursor/hooks.json`' => [
                ['hook_event_name' => 'stop', 'loop_count' => 0],
                ['hook_event_name' => 'stop', 'loop_count' => 1],
                ['followup_message' => self::REASON],
                null,
            ],
        ];

        $rows = [];
        foreach ($hooks as $after => $row) {
            $rows[self::AGENTS . ", $after"] = array_merge([$after], $row);
        }

        return $rows;
    }

    /**
     * @test
     * @dataProvider hooksThatNameTheProject
     *
     * They say where the project is, so it does not matter where the agent
     * works, nor that the path has a space.
     *
     * @param array<string, mixed> $expected
     */
    public function the_hook_finds_the_project_from_a_subdirectory(string $after, string $event, array $expected): void
    {
        $hook = $this->agentHook($after);
        $this->succeed('mkdir "my project" && mv .git .gitignore vendor "my project"');
        chdir('my project');
        $this->projectWith(['src/Broken.php']);
        chdir('src');

        $answer = $this->fire($hook, ['hook_event_name' => $event, 'stop_hook_active' => false]);

        $this->assertSame([0, $expected, ''], $answer);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public function hooksThatNameTheProject(): array
    {
        $block = ['decision' => 'block', 'reason' => self::REASON];

        return [
            'claude'                => ['## Configure the Claude Code stop hook', 'Stop', $block],
            'claude, blocking once' => ['### Avoid blocking forever', 'Stop', $block],
            'claude, before a tool' => [self::BEFORE_A_TOOL, 'PreToolUse', self::DENIED],
            'codex'                 => ['**OpenAI Codex CLI** — `.codex/hooks.json`', 'Stop', $block],
            'gemini'                => ['**Gemini CLI** — `.gemini/settings.json`', 'AfterAgent', ['decision' => 'deny'] + $block],
        ];
    }

    /** @test */
    public function the_hook_before_a_tool_denies_it_while_the_flow_fails(): void
    {
        $hook = $this->agentHook(self::BEFORE_A_TOOL);
        $this->projectWith(['src/Broken.php']);
        $event = ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']];

        $failing = $this->fire($hook, $event);
        file_put_contents('src/Broken.php', "<?php // fine\n");
        $passing = $this->fire($hook, $event);

        $this->assertSame([[0, self::DENIED, ''], [0, null, '']], [$failing, $passing]);
    }

    /** @test */
    public function the_hook_after_an_edit_checks_only_the_edited_file(): void
    {
        $after = '### Check only the file that was edited';
        $hook = $this->agentHook($after);
        $this->projectWith(['src/Broken.php', 'src/AlsoBroken.php', 'tests/Broken.php']);

        [$inPaths, $outside, $missing] = [getcwd() . '/src/Broken.php', getcwd() . '/tests/Broken.php', getcwd() . '/src/New.php'];
        // The agent may be in any directory of the project.
        chdir('src');
        $answers = [];
        foreach ([$inPaths, $outside, $missing] as $file) {
            $answers[$file] = $this->fire($hook, [
                'hook_event_name' => 'PostToolUse',
                'tool_name'       => 'Edit',
                'tool_input'      => ['file_path' => $file],
            ]);
        }

        $this->assertSame([
            $inPaths => [0, ['decision' => 'block', 'reason' => "## phpcs_src\n$inPaths"], ''],
            $outside => [0, null, ''],
            $missing => [0, null, ''],
        ], $answers, 'docs/' . self::AGENTS . ", $after");
    }

    /** @test The commit the page shows as rejected, with what it prints, and the one it says passes. */
    public function the_commit_msg_hook_of_the_quick_start_judges_the_commits_of_the_page(): void
    {
        $page = 'tools/commit-msg.md';
        $this->configurationFileBuilder->setBody($this->docExample($page, '## Quick start (preset)'));
        $this->configure();
        $this->follow($page, 'Then install the hooks so Git runs the job on every commit');
        $this->succeed('git add alfil.php');

        [$rejected, $printed] = explode("\n", $this->docExample($page, 'Now a commit whose subject'), 2);
        [$exitCode, $output] = $this->sh((string) substr($rejected, strlen('$ ')));

        $this->assertSame([1, 'initial'], [$exitCode, $this->subject()], "docs/$page, $rejected\n$output");
        foreach (explode("\n", trim($printed)) as $line) {
            $this->assertStringContainsString(trim($line), $output, "docs/$page, what this prints: $rejected");
        }

        $text = (string) file_get_contents(dirname(__DIR__, 3) . "/docs/$page");
        $found = preg_match('/^A valid one \(`(git commit [^`]+)`\) passes/m', $text, $valid);
        $this->assertSame(1, $found, "docs/$page no longer has the commit that passes in \"A valid one (`git commit …`) passes\".");
        $this->succeed($valid[1], "docs/$page, $valid[1]");

        $this->assertSame('feat(api): add user endpoint', $this->subject(), "docs/$page, $valid[1]");
    }

    /** @test */
    public function the_manual_invocations_of_commit_msg_accept_the_messages_of_the_page(): void
    {
        $page = 'tools/commit-msg.md';
        $this->configurationFileBuilder->setBody($this->docExample($page, '## Quick start (preset)'));
        $this->configure();
        file_put_contents('msg.txt', "feat(api): add user endpoint\n");

        $lines = str_replace('/tmp/msg.txt', 'msg.txt', $this->docExample($page, '## Manual invocation'));
        $output = $this->succeed($lines, "docs/$page, ## Manual invocation");

        $this->assertSame(2, substr_count($output, 'commit-format - OK'), $output);
        $this->assertTrue(json_decode((string) strstr($output, '{'), true)['success'] ?? null, $output);
    }

    /** @test Byte for byte: a reader compares it with the file in their repository. */
    public function the_hook_script_of_a_custom_command_is_the_one_of_the_page(): void
    {
        $page = 'configuration/hooks.md';
        $after = 'This generates `.alfil/hooks/pre-commit` with:';
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks($this->docFragment($this->docExample($page, '## Custom hook command'))['hooks'])
            ->addV3Flow('qa', ['lint'])
            ->addV3Job('lint', 'custom', ['script' => 'true']);
        $this->configure();

        $this->succeed('alfil hook');

        $this->assertSame($this->docExample($page, $after), file_get_contents('.alfil/hooks/pre-commit'), "docs/$page, $after");
    }

    /**
     * @test
     *
     * The guide from top to bottom, on a project of 4.0 that has a local
     * override and a run in its history. The job says which of the two
     * configurations it comes from.
     */
    public function the_guide_to_4_1_moves_a_project_to_the_alfil_directory(): void
    {
        $page = 'migration/to-4-1.md';
        $this->projectOf40();

        $this->follow($page, '## Moving the hooks');
        $this->follow($page, '## Moving the configuration');
        $this->succeed('git commit -m "chore: move the configuration" && alfil flow qa --save-history');
        $this->follow($page, 'To be rid of `.githooks/` sooner');
        $this->succeed('rmdir .githooks');
        $checked = $this->follow($page, '## Checking the result');
        $runs = $this->succeed('alfil profile:list qa --format=json');

        $result = "docs/$page, ## Checking the result";
        $this->assertStringContainsString('hooks path: .alfil/hooks (configured via core.hooksPath)', $checked, $result);
        $this->assertStringContainsString('Configuration file: .alfil/alfil.php', $checked, $result);
        $this->assertStringContainsString('Local override: .alfil/alfil.local.php', $checked, $result);
        $this->assertStringNotContainsStringIgnoringCase('deprecated', $checked, $result);
        $this->assertSame("local\nlocal\nlocal\n", file_get_contents('ran.log'), "docs/$page: what two commits and a run did");
        $this->assertCount(2, json_decode($runs, true)['runs'] ?? [], "docs/$page: the runs before and after the move\n$runs");
        $this->assertSame(
            [".alfil/alfil.php\n.alfil/hooks/pre-commit\n.gitignore\n", ''],
            [$this->succeed('git ls-files'), $this->succeed('git status --short')],
            "docs/$page: what ends up in git"
        );
        $this->assertSame(
            $this->docExample($page, '## Moving the hooks'),
            $this->docExample('cli/hook.md', '## Moving the hooks from `.githooks/`'),
            "docs/$page and docs/cli/hook.md must give the same commands"
        );
    }

    /**
     * The entry of an example that the agent runs, wherever its configuration
     * nests it.
     *
     * @return array<string, mixed>
     */
    private function agentHook(string $after): array
    {
        $hook = json_decode($this->docExample(self::AGENTS, $after), true);
        while (is_array($hook) && !isset($hook['command']) && !isset($hook['bash'])) {
            $hook = current(array_filter($hook, 'is_array'));
        }
        $this->assertIsArray($hook, 'docs/' . self::AGENTS . ": the example after \"$after\" is not JSON with a command to run.");

        return $hook;
    }

    /**
     * Hands a hook the event its agent sends, the way that agent runs it.
     *
     * @param array<string, mixed> $hook
     * @param array<string, mixed> $event
     * @return array{0: int|null, 1: mixed, 2: string} exit code, answer (null when it prints nothing), stderr
     */
    private function fire(array $hook, array $event): array
    {
        $command = [isset($hook['bash']) ? 'bash' : 'sh', '-c', $hook['bash'] ?? $hook['command']];
        $project = trim((string) shell_exec('git rev-parse --show-toplevel'));
        $environment = ['CLAUDE_PROJECT_DIR' => $project, 'GEMINI_PROJECT_DIR' => $project];
        $process = new Process($command, null, $environment, (string) json_encode($event), 60);
        $process->run();
        $printed = $process->getOutput();

        return [
            $process->getExitCode(),
            $printed === '' ? null : json_decode($printed, true) ?? $printed,
            $process->getErrorOutput(),
        ];
    }

    /**
     * The flow `qa` and its job `phpcs_src`, which the examples name: it fails
     * and says which files of `src` have the word "broken". Those given do,
     * and are not committed.
     *
     * @param string[] $broken
     */
    private function projectWith(array $broken): void
    {
        file_put_contents('check.sh', "! grep -rl broken \"\$@\"\n");
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('qa', ['phpcs_src'])
            ->addV3Job('phpcs_src', 'custom', ['executable-path' => 'sh check.sh', 'paths' => ['src'], 'accelerable' => true]);
        $this->configure();
        $this->succeed('git add -A && git commit --quiet -m "chore: start"');

        mkdir('src');
        mkdir('tests');
        foreach ($broken as $file) {
            file_put_contents($file, "<?php // broken\n");
        }
    }

    /** The hooks and the history in `.githooks/`; the configuration in the root, with an override git ignores. */
    private function projectOf40(): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->addV3Flow('qa', ['lint'])
            ->addV3Job('lint', 'custom', ['script' => 'echo shared >> ran.log']);
        $this->configure();
        $this->configurationFileBuilder->withoutDefaults()->addV3Job('lint', 'custom', ['script' => 'echo local >> ran.log']);
        $this->configure('alfil.local.php');
        file_put_contents('.gitignore', "/vendor/\nran.log\nalfil.local.php\n.githooks/history/\n");
        mkdir('.githooks/history', 0755, true);
        file_put_contents('.githooks/history/20260101-100000-qa.json', (string) json_encode([
            'version' => 2, 'flow' => 'qa', 'totalTime' => '1.00s', 'passed' => 1, 'failed' => 0, 'skipped' => 0,
            'runtime' => ['startedAt' => '2026-01-01T10:00:00+00:00'], 'jobs' => [],
        ]));
        file_put_contents('.githooks/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod('.githooks/pre-commit', 0755);
        $this->succeed('git add -A && git commit --quiet -m "chore: start" && git config core.hooksPath .githooks');
    }

    /** Writes what the builder has, in the sandbox. */
    private function configure(string $file = 'alfil.php'): void
    {
        file_put_contents($file, $this->configurationFileBuilder->buildV3Php());
    }

    /** Runs the lines of an example as they are. Returns what they print. */
    private function follow(string $page, string $after): string
    {
        return $this->succeed($this->docExample($page, $after), "docs/$page, $after");
    }

    /** Runs lines that all have to succeed. Returns what they print. */
    private function succeed(string $lines, string $what = ''): string
    {
        [$exitCode, $output] = $this->sh($lines);
        $this->assertSame(0, $exitCode, "$what\n$output");

        return $output;
    }

    /**
     * Up to the first line that fails, and with `alfil` on the PATH, which is
     * how the pages write it.
     *
     * @return array{0: int|null, 1: string} exit code, and stdout and stderr one after the other
     */
    private function sh(string $lines): array
    {
        $path = getcwd() . '/vendor/bin' . PATH_SEPARATOR . getenv('PATH');
        $process = new Process(['sh', '-e', '-c', $lines], null, ['PATH' => $path], null, 60);
        $process->run();

        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    private function subject(): string
    {
        return trim((string) shell_exec('git log -1 --format=%s'));
    }
}
