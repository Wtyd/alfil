<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Doubles\StdinReaderFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * `--agent` end to end on the three execution commands: the agent picks the
 * shape of the answer and where `--hook-input` finds the event, the files and
 * the loop guard; a value that is not an agent stops the command before any
 * job runs.
 *
 * The only job is a linter over `testsDir/src` that always fails and writes
 * every argument it receives to a log: its absence means no job ran, and its
 * lines are exactly the files the job was given.
 *
 * Factor table: tests/Unit/Output/factors-agent-hook.md (section `--agent`).
 */
class AgentOptionTest extends SystemTestCase
{
    private const REASON = '"## lint_src\nboom"';

    private string $root;

    private string $configPath;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        // The real FileUtils: matching a file against a job's `paths` walks the
        // directory on disk, which the default fake answers "no" to.
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);

        $this->root = getcwd() . '/' . self::TESTS_PATH;
        $this->configPath = $this->root . '/githooks.php';
        $this->logPath = $this->root . '/job-args.log';

        @mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/src/Ok.php', '<?php // ok');
        file_put_contents($this->root . '/src/Other.php', '<?php // ok');
        file_put_contents(
            $this->root . '/lint.sh',
            "for arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> $this->logPath; done\necho boom\nexit 1\n"
        );

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa'      => ['jobs' => ['lint_src']],
            ])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function commands(): array
    {
        return [
            'flow'  => ['flow qa'],
            'flows' => ['flows qa'],
            'job'   => ['job lint_src'],
        ];
    }

    /**
     * @test
     * @dataProvider answers
     */
    public function each_agent_gets_the_answer_its_protocol_reads(string $command, string $agent, string $event, string $expected): void
    {
        $this->artisan("$command --format=agent-hook --agent=$agent --hook-event=$event --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput($expected);

        $this->assertFileExists($this->logPath, 'the job must have run');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function answers(): array
    {
        $reason = self::REASON;
        $shapes = [
            'copilot' => [
                'stop'          => "{\"decision\":\"block\",\"reason\":$reason}",
                'pre-tool-use'  => "{\"permissionDecision\":\"deny\",\"permissionDecisionReason\":$reason}",
                'post-tool-use' => "{\"additionalContext\":$reason}",
            ],
            'codex' => [
                'stop'          => "{\"decision\":\"block\",\"reason\":$reason}",
                'pre-tool-use'  => '{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny",'
                    . "\"permissionDecisionReason\":$reason}}",
                'post-tool-use' => "{\"hookSpecificOutput\":{\"hookEventName\":\"PostToolUse\",\"additionalContext\":$reason}}",
            ],
            'gemini' => [
                'stop'          => "{\"decision\":\"deny\",\"reason\":$reason}",
                'pre-tool-use'  => "{\"decision\":\"deny\",\"reason\":$reason}",
                'post-tool-use' => "{\"hookSpecificOutput\":{\"additionalContext\":$reason}}",
            ],
            'cursor' => [
                'stop'          => "{\"followup_message\":$reason}",
                'pre-tool-use'  => '{"permission":"deny","user_message":"Alfil: the QA checks failed; the agent has the details.",'
                    . "\"agent_message\":$reason}",
                'post-tool-use' => "{\"additional_context\":$reason}",
            ],
        ];

        $cases = [];
        foreach ($shapes as $agent => $events) {
            foreach ($events as $event => $expected) {
                $cases["flow · $agent · $event"] = ['flow qa', $agent, $event, $expected];
            }
        }
        foreach (['flows' => 'flows qa', 'job' => 'job lint_src'] as $label => $command) {
            $cases["$label · cursor · stop"] = [$command, 'cursor', 'stop', $shapes['cursor']['stop']];
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commands
     *
     * AC-005: the default agent, and `claude` typed, are the run nobody passed
     * the option to.
     */
    public function claude_typed_is_the_same_run_as_no_option(string $command): void
    {
        $withoutOption = $this->capture("$command --format=agent-hook");

        $this->assertSame($withoutOption, $this->capture("$command --format=agent-hook --agent=claude"));
        $this->assertSame($withoutOption, $this->capture("$command --format=agent-hook --agent="));
        $this->assertStringContainsString('{"decision":"block","reason":' . self::REASON . '}', $withoutOption['output']);
    }

    /**
     * @test
     * @dataProvider events
     *
     * Each agent names the event and the edited file in its own way: the run
     * takes both from where that agent puts them.
     *
     * @param array<string, mixed> $event
     * @param string[] $files
     */
    public function hook_input_reads_the_event_and_the_files_where_the_agent_puts_them(
        string $agent,
        array $event,
        string $expected,
        array $files
    ): void {
        $this->pipe($event);

        $this->artisan("flow qa --format=agent-hook --agent=$agent --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput($expected);

        $this->assertSame(array_map([$this, 'path'], $files), $this->jobArguments());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string[]}>
     */
    public function events(): array
    {
        $reason = self::REASON;
        $ok = getcwd() . '/' . self::TESTS_PATH . '/src/Ok.php';
        $other = getcwd() . '/' . self::TESTS_PATH . '/src/Other.php';
        $patch = "*** Begin Patch\n*** Update File: $ok\n*** Add File: $other\n*** End Patch";

        return [
            'copilot, toolArgs as a JSON string' => [
                'copilot',
                ['hook_event_name' => 'PreToolUse', 'toolArgs' => json_encode(['path' => $ok])],
                "{\"permissionDecision\":\"deny\",\"permissionDecisionReason\":$reason}",
                ['src/Ok.php'],
            ],
            'codex, a patch over two files' => [
                'codex',
                ['hook_event_name' => 'PostToolUse', 'tool_input' => ['command' => $patch]],
                "{\"hookSpecificOutput\":{\"hookEventName\":\"PostToolUse\",\"additionalContext\":$reason}}",
                ['src/Ok.php', 'src/Other.php'],
            ],
            'gemini, its own event names' => [
                'gemini',
                ['hook_event_name' => 'BeforeTool', 'tool_input' => ['file_path' => $ok]],
                "{\"decision\":\"deny\",\"reason\":$reason}",
                ['src/Ok.php'],
            ],
            'cursor, the file at the root' => [
                'cursor',
                ['hook_event_name' => 'postToolUse', 'file_path' => $ok],
                "{\"additional_context\":$reason}",
                ['src/Ok.php'],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider loopGuards
     *
     * Each agent says "I am already continuing from a stop hook" in its own
     * way. Only that agent's way lets it go: the key of another agent is not
     * read, so the run goes ahead and blocks.
     *
     * @param array<string, mixed> $event
     */
    public function only_the_loop_guard_of_the_agent_lets_it_go(string $agent, array $event, bool $silent): void
    {
        $this->pipe($event);

        $tester = $this->artisan("flow qa --format=agent-hook --agent=$agent --hook-input --config=$this->configPath")
            ->assertExitCode(0);
        $silent ? $tester->notContainsStringInOutput('boom') : $tester->containsStringInOutput('boom');
        $tester->run();

        $this->assertSame(!$silent, is_file($this->logPath), $silent ? 'no job may run once the agent is continuing' : 'the job must have run');
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: bool}>
     */
    public function loopGuards(): array
    {
        return [
            'cursor, loop_count 1'     => ['cursor', ['hook_event_name' => 'stop', 'loop_count' => 1], true],
            'cursor, loop_count 0'     => ['cursor', ['hook_event_name' => 'stop', 'loop_count' => 0], false],
            'cursor, Claude\'s key'    => ['cursor', ['hook_event_name' => 'stop', 'stop_hook_active' => true], false],
            'gemini, stop_hook_active' => ['gemini', ['hook_event_name' => 'AfterAgent', 'stop_hook_active' => true], true],
            'copilot, Cursor\'s key'   => ['copilot', ['hook_event_name' => 'Stop', 'loop_count' => 3], false],
        ];
    }

    /**
     * @test
     * @dataProvider refusals
     */
    public function a_refused_agent_runs_no_job(string $command, string $flags, string $error): void
    {
        $this->artisan("$command $flags --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput($error);

        $this->assertFileDoesNotExist($this->logPath, 'no job may run when the invocation is refused');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public function refusals(): array
    {
        $flags = [
            'not an agent'    => [
                '--format=agent-hook --agent=grok',
                "--agent expects one of: claude, copilot, codex, gemini, cursor; got 'grok'.",
            ],
            'another format'  => ['--format=json --agent=cursor', '--agent only applies to --format=agent-hook.'],
            'no format'       => ['--agent=gemini', '--agent only applies to --format=agent-hook.'],
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($flags as $flagLabel => [$flag, $error]) {
                $cases["$label · $flagLabel"] = [$command, $flag, $error];
            }
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function pipe(array $event): void
    {
        $this->app->instance(StdinReader::class, new StdinReaderFake((string) json_encode($event)));
    }

    private function path(string $relative): string
    {
        return $this->root . '/' . $relative;
    }

    /**
     * @return string[] the arguments the job received, one per line
     */
    private function jobArguments(): array
    {
        return is_file($this->logPath)
            ? explode("\n", trim((string) file_get_contents($this->logPath)))
            : [];
    }

    /**
     * @return array{output: string, exitCode: int}
     */
    private function capture(string $command): array
    {
        $before = strlen((string) $this->getActualOutput());
        $exitCode = $this->artisan("$command --config=$this->configPath")->run();

        return [
            'output'   => substr((string) $this->getActualOutput(), $before),
            'exitCode' => $exitCode,
        ];
    }
}
