<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Doubles\FileUtilsFake;
use Tests\Doubles\StdinReaderFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * `--hook-input` end to end on the three execution commands, with the agent's
 * hook event served by a stand-in for stdin.
 *
 * The only job is a linter over `testsDir/src` that always fails and writes
 * every argument it receives to a log. The log is the witness: its absence
 * means no job ran, and its lines are exactly the files the job was given.
 *
 * Factor table: tests/Unit/Output/factors-agent-hook.md (section `--hook-input`).
 */
class HookInputOptionTest extends SystemTestCase
{
    private const BLOCK = '{"decision":"block","reason":"## lint_src\nboom"}';
    private const DENY = '{"hookSpecificOutput":{"hookEventName":"PreToolUse",'
        . '"permissionDecision":"deny","permissionDecisionReason":"## lint_src\nboom"}}';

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

        foreach (['src', 'src-other', 'docs'] as $dir) {
            @mkdir($this->root . '/' . $dir, 0777, true);
        }
        file_put_contents($this->root . '/src/Ok.php', '<?php // ok');
        file_put_contents($this->root . '/src/a,b.php', '<?php // a comma is part of this name');
        file_put_contents($this->root . '/src-other/Sibling.php', '<?php // same prefix, another directory');
        file_put_contents($this->root . '/docs/readme.md', '# docs');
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
     * @param array<string, mixed> $event
     */
    private function pipe(array $event): StdinReaderFake
    {
        return $this->pipeRaw((string) json_encode($event));
    }

    private function pipeRaw(string $stdin): StdinReaderFake
    {
        $fake = new StdinReaderFake($stdin);
        $this->app->instance(StdinReader::class, $fake);

        return $fake;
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
     * @dataProvider commands
     *
     * The loop guard: the agent is already continuing because a stop hook blocked
     * it, so this run says nothing and — the point of the guard — runs nothing.
     */
    public function an_agent_already_continuing_from_a_stop_hook_is_let_go_without_running_a_job(string $command): void
    {
        $this->pipe(['hook_event_name' => 'Stop', 'stop_hook_active' => true]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision');

        $this->assertFileDoesNotExist($this->logPath, 'no job may run once the agent is continuing from a stop hook');
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function the_first_stop_runs_and_blocks(string $command): void
    {
        $this->pipe(['hook_event_name' => 'Stop', 'stop_hook_active' => false]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        // No file in a Stop event: the job runs over its configured paths.
        $this->assertSame([self::TESTS_PATH . '/src'], $this->jobArguments());
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function the_edited_file_is_the_only_one_the_job_checks(string $command): void
    {
        $this->pipe(['hook_event_name' => 'PostToolUse', 'tool_input' => ['file_path' => $this->path('src/Ok.php')]]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        $this->assertSame([$this->path('src/Ok.php')], $this->jobArguments());
    }

    /**
     * @test
     * @dataProvider commandsAndFilesNobodyChecks
     *
     * AC-003. A file outside the job's `paths`, in a sibling directory that only
     * shares the prefix, or not on disk yet: nothing to say, and no job run.
     */
    public function a_file_no_job_checks_ends_the_run_in_silence(string $command, string $file): void
    {
        $this->pipe(['hook_event_name' => 'PostToolUse', 'tool_input' => ['file_path' => $this->path($file)]]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision')
            ->notContainsStringInOutput('does not exist')
            ->notContainsStringInOutput('none of the provided files');

        $this->assertFileDoesNotExist($this->logPath, 'the job must not run for a file outside its paths');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndFilesNobodyChecks(): array
    {
        $files = [
            'outside the paths'         => 'docs/readme.md',
            'sibling with same prefix'  => 'src-other/Sibling.php',
            'inside the paths, missing' => 'src/NotWrittenYet.php',
            'outside the paths, missing' => 'docs/missing.md',
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($files as $fileLabel => $file) {
                $cases["$label · $fileLabel"] = [$command, $file];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commandsAndEditedFiles
     *
     * A job that is not accelerable cannot be handed a file: beside one that
     * looks at the edited file alone, it checks its own paths as always.
     */
    public function a_job_that_is_not_accelerable_checks_its_paths_whatever_was_edited(
        string $command,
        string $file,
        bool $lintRunsOnIt
    ): void {
        $this->configurationFileBuilder
            ->addV3Job('audit', 'custom', [
                'script' => 'sh ' . self::TESTS_PATH . '/lint.sh audit',
                'paths'  => [self::TESTS_PATH . '/src'],
            ])
            ->addV3Flow('qa', ['lint_src', 'audit'])
            ->buildInFileSystem();
        $this->pipe(['hook_event_name' => 'PostToolUse', 'tool_input' => ['file_path' => $this->path($file)]]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('## audit\nboom"}');

        $this->assertSame(
            array_merge($lintRunsOnIt ? [$this->path($file)] : [], ['audit', self::TESTS_PATH . '/src']),
            $this->jobArguments()
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function commandsAndEditedFiles(): array
    {
        return [
            'flow · a file inside the paths'   => ['flow qa', 'src/Ok.php', true],
            'flow · a file outside the paths'  => ['flow qa', 'docs/readme.md', false],
            'flows · a file inside the paths'  => ['flows qa', 'src/Ok.php', true],
            'flows · a file outside the paths' => ['flows qa', 'docs/readme.md', false],
            'job · a file inside the paths'    => ['job audit', 'src/Ok.php', false],
            'job · a file outside the paths'   => ['job audit', 'docs/readme.md', false],
        ];
    }

    /**
     * @test
     * @dataProvider commands
     *
     * `--files` is a comma-separated list; the path of the event is one path.
     */
    public function a_comma_in_the_file_name_is_not_a_separator(string $command): void
    {
        $this->pipe(['tool_input' => ['file_path' => $this->path('src/a,b.php')]]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        $this->assertSame([$this->path('src/a,b.php')], $this->jobArguments());
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function a_relative_file_path_is_taken_from_the_working_directory(string $command): void
    {
        $this->pipe(['tool_input' => ['file_path' => self::TESTS_PATH . '/src/Ok.php']]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        $this->assertSame([$this->path('src/Ok.php')], $this->jobArguments());
    }

    /**
     * @test
     * @dataProvider commandsAndRoundaboutPaths
     *
     * The agent names the file the way it sees the project: through a symlink,
     * or with `..` in the middle. PHP's working directory is the physical path,
     * so matching the name as sent would find the file outside every job's
     * `paths` and the hook would say nothing, on every edit, for good.
     */
    public function a_file_named_through_a_symlink_or_dot_dot_is_still_the_file_it_is(
        string $command,
        string $route
    ): void {
        $link = sys_get_temp_dir() . '/alfil-hook-input-link-' . getmypid();
        @unlink($link);
        symlink($this->root, $link);
        $filePath = str_replace(['{root}', '{link}'], [$this->root, $link], $route);

        try {
            $this->pipe(['tool_input' => ['file_path' => $filePath]]);

            $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
                ->assertExitCode(0)
                ->containsStringInOutput(self::BLOCK);

            $this->assertSame([$this->path('src/Ok.php')], $this->jobArguments());
        } finally {
            unlink($link);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndRoundaboutPaths(): array
    {
        $routes = [
            'through a symlink to the project'   => '{link}/src/Ok.php',
            'dot-dot inside the paths'           => '{root}/src/../src/Ok.php',
            'dot-dot from outside the paths'     => '{root}/docs/../src/Ok.php',
            'symlink and dot-dot'                => '{link}/docs/../src/Ok.php',
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($routes as $routeLabel => $route) {
                $cases["$label · $routeLabel"] = [$command, $route];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commands
     *
     * The other direction: a name that starts inside the paths and walks out of
     * them is a file outside the paths.
     */
    public function a_dot_dot_route_that_leaves_the_paths_is_outside_them(string $command): void
    {
        $this->pipe(['tool_input' => ['file_path' => $this->path('src/../docs/readme.md')]]);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision');

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @test
     * @dataProvider commands
     *
     * What is typed wins. `--files` names Ok.php, the event names the other file:
     * the job gets Ok.php.
     */
    public function files_typed_on_the_command_line_win_over_the_file_of_the_event(string $command): void
    {
        $this->pipe(['tool_input' => ['file_path' => $this->path('src/a,b.php')]]);
        $typed = self::TESTS_PATH . '/src/Ok.php';

        $this->artisan("$command --format=agent-hook --hook-input --files=$typed --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        $this->assertSame([$typed], $this->jobArguments());
    }

    /**
     * @test
     * @dataProvider commands
     *
     * The working tree is faked as clean, so the set `--fast-dirty` defines is
     * empty and the job is skipped. The fake would match Ok.php against the job's
     * paths: had the file of the event won, the job would have run and blocked.
     */
    public function a_fast_mode_typed_on_the_command_line_wins_over_the_file_of_the_event(string $command): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setWorktreeDiffFiles([]);
        $fileUtils->setFilesThatShouldBeFoundInDirectories([self::TESTS_PATH . '/src/Ok.php']);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $this->pipe(['tool_input' => ['file_path' => $this->path('src/Ok.php')]]);

        $this->artisan("$command --format=agent-hook --hook-input --fast-dirty --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision');

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @test
     * @dataProvider commandsAndEvents
     */
    public function the_payload_takes_the_shape_of_the_event_that_fired(
        string $command,
        string $eventName,
        string $eventFlag,
        string $expected
    ): void {
        $this->pipe(['hook_event_name' => $eventName, 'tool_input' => ['file_path' => $this->path('src/Ok.php')]]);

        $this->artisan("$command --format=agent-hook --hook-input $eventFlag --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput($expected);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function commandsAndEvents(): array
    {
        $events = [
            'PreToolUse from stdin'                 => ['PreToolUse', '', self::DENY],
            'PostToolUse from stdin'                => ['PostToolUse', '', self::BLOCK],
            'an event with no shape of its own'     => ['SubagentStop', '', self::BLOCK],
            'the option wins over PreToolUse'       => ['PreToolUse', '--hook-event=stop', self::BLOCK],
            'the option wins over PostToolUse'      => ['PostToolUse', '--hook-event=pre-tool-use', self::DENY],
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($events as $eventLabel => [$eventName, $flag, $expected]) {
                $cases["$label · $eventLabel"] = [$command, $eventName, $flag, $expected];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commandsAndUnreadableStdin
     */
    public function an_event_that_cannot_be_read_is_refused_before_any_job_runs(
        string $command,
        string $stdin,
        string $expectedError
    ): void {
        $this->pipeRaw($stdin);

        $this->artisan("$command --format=agent-hook --hook-input --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput($expectedError)
            ->notContainsStringInOutput('decision');

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndUnreadableStdin(): array
    {
        $inputs = [
            'nothing piped' => ['', "--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty."],
            'not JSON'      => ['stop', "--hook-input expects the agent's hook event as a JSON object on stdin"],
            'a list'        => ['[]', "--hook-input expects the agent's hook event as a JSON object on stdin"],
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($inputs as $inputLabel => [$stdin, $error]) {
                $cases["$label · $inputLabel"] = [$command, $stdin, $error];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function the_option_under_another_format_is_refused_without_reading_stdin(string $command): void
    {
        $stdin = $this->pipe(['stop_hook_active' => true]);

        $this->artisan("$command --format=json --hook-input --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('--hook-input only applies to --format=agent-hook.');

        $this->assertSame(0, $stdin->reads);
        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @test
     * @dataProvider commands
     *
     * Without the option stdin belongs to whoever piped it: the command neither
     * reads it nor obeys it. The event below would silence the run if it were read.
     */
    public function without_the_option_stdin_is_neither_read_nor_obeyed(string $command): void
    {
        $stdin = $this->pipe(['stop_hook_active' => true, 'hook_event_name' => 'PreToolUse']);

        $this->artisan("$command --format=agent-hook --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput(self::BLOCK);

        $this->assertSame(0, $stdin->reads);
    }
}
