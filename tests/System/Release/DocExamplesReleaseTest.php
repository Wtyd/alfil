<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;
use Tests\Utils\Traits\DocExampleTrait;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * The examples of the documentation that take the binary, a shell and git: the
 * hooks of the agents. They run as they are written, in a throwaway git
 * repository with the binary in `vendor/bin`.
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
        $job = [
            'type'            => 'custom',
            'executable-path' => 'sh check.sh',
            'paths'           => ['src'],
            'accelerable'     => true,
        ];
        file_put_contents('check.sh', "! grep -rl broken \"\$@\"\n");
        $this->configure(['flows' => ['qa' => ['jobs' => ['phpcs_src']]], 'jobs' => ['phpcs_src' => $job]]);
        $this->succeed('git add -A && git commit --quiet -m "chore: start"');

        mkdir('src');
        mkdir('tests');
        foreach ($broken as $file) {
            file_put_contents($file, "<?php // broken\n");
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configure(array $config, string $file = 'alfil.php'): void
    {
        file_put_contents($file, "<?php\nreturn " . var_export($config, true) . ";\n");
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
}
