<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Tests\Utils\TestCase\UnitTestCase;

/**
 * `--hook-input` reads the hook event an AI agent pipes to the command and
 * turns it into three decisions: whether to run at all, which file to check,
 * and which event to answer.
 *
 * Invariants (factor table: tests/Unit/Output/factors-agent-hook.md, table B):
 *  (a) without the option stdin is never read;
 *  (b) `stop_hook_active: true` means nothing runs;
 *  (c) an event that cannot be read is refused, never run as if absent;
 *  (d) what is typed on the command line wins over what the event carries.
 */
class ResolvesHookInputTest extends UnitTestCase
{
    private const NOT_THE_FORMAT = '<error>--hook-input only applies to --format=agent-hook.</error>';
    private const EMPTY = "<error>--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty.</error>";
    private const NOT_AN_OBJECT = "<error>--hook-input expects the agent's hook event as a JSON object on stdin; "
        . 'what arrived is not one.</error>';

    private string $dir;

    private string $existingFile;

    private string $missingFile;

    protected function setUp(): void
    {
        parent::setUp();

        // The canonical temp directory: on Windows it comes under its short (8.3) name, and a
        // link keeps its target as written, so one file would have two canonical names.
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/alfil-hook-input-' . uniqid('', true);
        mkdir($this->dir);
        // The name carries what a CSV would split or trim.
        $this->existingFile = $this->dir . '/a,b ñ.php';
        file_put_contents($this->existingFile, '<?php');
        $this->missingFile = $this->dir . '/not-written-yet.php';
    }

    protected function tearDown(): void
    {
        foreach (array_diff((array) scandir($this->dir), ['.', '..']) as $file) {
            unlink("$this->dir/$file");
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function command(array $options, string $stdin): ResolvesHookInputCommandDouble
    {
        $double = new ResolvesHookInputCommandDouble($stdin);
        $double->options = $options + [
            'format' => 'agent-hook', 'hook-input' => false, 'hook-event' => null,
            'files' => null, 'files-from' => null, 'fast' => false, 'fast-branch' => false, 'fast-dirty' => false,
        ];

        return $double;
    }

    private function event(?string $file, bool $stopHookActive = false, ?string $eventName = null): string
    {
        $event = ['stop_hook_active' => $stopHookActive];
        if ($eventName !== null) {
            $event['hook_event_name'] = $eventName;
        }
        if ($file !== null) {
            $event['tool_input'] = ['file_path' => $file];
        }

        return (string) json_encode($event);
    }

    /**
     * @test
     * @dataProvider withoutTheOption
     *
     * Invariant (a). A run from a terminal has no piped stdin: reading it would
     * hang the command, and in a pipeline it would swallow someone else's input.
     *
     * @param array<string, mixed> $options
     */
    public function without_the_option_stdin_is_never_read(array $options, string $expectedEvent): void
    {
        // Everything the event could trigger is in it — and none of it may happen.
        $double = $this->command($options, $this->event($this->existingFile, true, 'PreToolUse'));

        $this->assertSame(['event' => $expectedEvent, 'silent' => false, 'agent' => 'claude'], $double->call());
        $this->assertSame(0, $double->stdin->reads);
        $this->assertNull($double->files());
        $this->assertSame([], $double->errLines);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public function withoutTheOption(): array
    {
        return [
            'option false'                 => [['hook-input' => false], 'stop'],
            'option false · explicit event' => [['hook-input' => false, 'hook-event' => 'pre-tool-use'], 'pre-tool-use'],
            'option false · text format'   => [['hook-input' => false, 'format' => 'text'], 'stop'],
        ];
    }

    /** @test The option is not even declared (a command that does not offer it). */
    public function a_command_without_the_option_declared_never_reads_stdin(): void
    {
        $double = new ResolvesHookInputCommandDouble($this->event($this->existingFile, true));
        $double->options = ['format' => 'agent-hook'];

        $this->assertSame(['event' => 'stop', 'silent' => false, 'agent' => 'claude'], $double->call());
        $this->assertSame(0, $double->stdin->reads);
    }

    /**
     * @test
     * @dataProvider otherFormats
     *
     * @param mixed $format
     */
    public function the_option_under_another_format_is_refused_without_reading_stdin($format): void
    {
        $double = $this->command(['hook-input' => true, 'format' => $format], $this->event(null));

        $this->assertNull($double->call());
        $this->assertSame([self::NOT_THE_FORMAT], $double->errLines);
        $this->assertSame(0, $double->stdin->reads);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public function otherFormats(): array
    {
        return [
            'no format'        => [null],
            'empty'            => [''],
            'text'             => ['text'],
            'json'             => ['json'],
            'near-miss format' => ['agent_hook'],
        ];
    }

    /**
     * @test
     * @dataProvider unreadableStdin
     *
     * Invariant (c).
     */
    public function an_event_that_cannot_be_read_is_refused(string $stdin, string $expectedError): void
    {
        $double = $this->command(['hook-input' => true], $stdin);

        $this->assertNull($double->call());
        $this->assertSame([$expectedError], $double->errLines);
        $this->assertSame(1, $double->stdin->reads);
        $this->assertNull($double->files());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function unreadableStdin(): array
    {
        return [
            'empty (nothing piped, or a terminal)' => ['', self::EMPTY],
            'whitespace'                           => ["\n", self::EMPTY],
            'not JSON'                             => ['stop_hook_active=true', self::NOT_AN_OBJECT],
            'a list'                               => ['[]', self::NOT_AN_OBJECT],
        ];
    }

    /**
     * @test
     * @dataProvider stopHookActiveRuns
     *
     * Invariant (b): once the agent is continuing from a stop hook, nothing is
     * run — whatever else the event or the command line says.
     *
     * @param array<string, mixed> $options
     */
    public function an_agent_already_continuing_from_a_stop_hook_is_let_go(array $options, bool $withFile): void
    {
        $double = $this->command(
            ['hook-input' => true] + $options,
            $this->event($withFile ? $this->existingFile : null, true)
        );

        $this->assertSame(['event' => 'stop', 'silent' => true, 'agent' => 'claude'], $double->call());
        $this->assertNull($double->files());
        $this->assertSame([], $double->errLines);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public function stopHookActiveRuns(): array
    {
        return [
            'plain'           => [[], false],
            'with a file'     => [[], true],
            'with --fast-dirty' => [['fast-dirty' => true], false],
            'with --files'    => [['files' => 'src'], true],
        ];
    }

    /** @test A broken invocation is reported even when the event would have let the agent go. */
    public function an_invalid_hook_event_is_refused_even_when_the_agent_is_continuing(): void
    {
        $double = $this->command(['hook-input' => true, 'hook-event' => 'PreToolUse'], $this->event(null, true));

        $this->assertNull($double->call());
        $this->assertSame(
            ["<error>--hook-event expects one of: stop, pre-tool-use, post-tool-use; got 'PreToolUse'.</error>"],
            $double->errLines
        );
    }

    /** @test The file of the tool call becomes the input set, byte for byte. */
    public function the_file_of_the_event_becomes_the_input_set(): void
    {
        $double = $this->command(['hook-input' => true], $this->event($this->existingFile));

        $this->assertSame(['event' => 'stop', 'silent' => false, 'agent' => 'claude'], $double->call());

        $files = $double->files();
        $this->assertNotNull($files);
        // One entry: the comma and the space are part of the name.
        $this->assertSame([$this->slashed(realpath($this->existingFile))], $files->getValid());
        $this->assertSame([[], [], 1], [$files->getInvalid(), $files->getExcluded(), $files->getTotalProvided()]);
    }

    /**
     * @test
     * @dataProvider roundaboutNames
     *
     * The input set carries the canonical path, whatever route the event took to
     * name the file: the matcher compares it with the physical working directory.
     */
    public function the_file_enters_the_input_set_under_its_canonical_path(string $route): void
    {
        $link = $this->dir . '-link';
        symlink($this->dir, $link);

        try {
            $double = $this->command(
                ['hook-input' => true],
                $this->event(str_replace(
                    ['{dirname}', '{dir}', '{link}'],
                    [basename($this->dir), $this->dir, $link],
                    $route
                ))
            );

            $this->assertSame(['event' => 'stop', 'silent' => false, 'agent' => 'claude'], $double->call());
            $files = $double->files();
            $this->assertNotNull($files);
            $this->assertSame([$this->slashed(realpath($this->existingFile))], $files->getValid());
        } finally {
            $this->removeLink($link);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function roundaboutNames(): array
    {
        return [
            'plain'             => ['{dir}/a,b ñ.php'],
            'through a symlink' => ['{link}/a,b ñ.php'],
            'with dot-dot'      => ['{dir}/../' . '{dirname}/a,b ñ.php'],
            'with a dot'        => ['{dir}/./a,b ñ.php'],
        ];
    }

    /**
     * @test A PreToolUse on a `Write` names a file that is not there yet: there is
     *       nothing to check, and it is not an error.
     */
    public function a_file_that_does_not_exist_means_there_is_nothing_to_run(): void
    {
        $double = $this->command(['hook-input' => true], $this->event($this->missingFile));

        $this->assertSame(['event' => 'stop', 'silent' => true, 'agent' => 'claude'], $double->call());
        $this->assertNull($double->files());
        $this->assertSame([], $double->errLines);
    }

    /** @test A directory is not the file of an Edit or a Write. */
    public function a_directory_is_not_a_file_to_check(): void
    {
        $double = $this->command(['hook-input' => true], $this->event($this->dir));

        $this->assertSame(['event' => 'stop', 'silent' => true, 'agent' => 'claude'], $double->call());
        $this->assertNull($double->files());
    }

    /**
     * @test
     * @dataProvider setDefiningFlags
     *
     * Invariant (d): the set typed on the command line is the set that runs. The
     * file of the event is dropped whether it exists or not — a missing one must
     * not silence a run the user asked for by flag.
     *
     * @param array<string, mixed> $flag
     */
    public function a_set_typed_on_the_command_line_wins_over_the_file_of_the_event(array $flag, bool $fileExists): void
    {
        $double = $this->command(
            ['hook-input' => true] + $flag,
            $this->event($fileExists ? $this->existingFile : $this->missingFile)
        );

        $this->assertSame(['event' => 'stop', 'silent' => false, 'agent' => 'claude'], $double->call());
        $this->assertNull($double->files());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public function setDefiningFlags(): array
    {
        $flags = [
            '--files'       => ['files' => 'src'],
            '--files-from'  => ['files-from' => 'changed.txt'],
            '--fast'        => ['fast' => true],
            '--fast-branch' => ['fast-branch' => true],
            '--fast-dirty'  => ['fast-dirty' => true],
        ];

        $cases = [];
        foreach ($flags as $label => $flag) {
            $cases["$label · file exists"] = [$flag, true];
            $cases["$label · file missing"] = [$flag, false];
        }

        return $cases;
    }

    /** @test An empty `--files=` is not a set: the file of the event still applies. */
    public function an_empty_files_value_does_not_define_a_set(): void
    {
        $double = $this->command(['hook-input' => true, 'files' => '', 'files-from' => ''], $this->event($this->existingFile));

        $double->call();

        $this->assertNotNull($double->files());
    }

    /**
     * @test
     * @dataProvider eventSources
     */
    public function the_event_comes_from_the_option_first_and_from_stdin_second(
        ?string $option,
        ?string $eventName,
        string $expected
    ): void {
        $double = $this->command(
            ['hook-input' => true, 'hook-event' => $option],
            $this->event(null, false, $eventName)
        );

        $this->assertSame(['event' => $expected, 'silent' => false, 'agent' => 'claude'], $double->call());
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}>
     */
    public function eventSources(): array
    {
        return [
            'neither'                          => [null, null, 'stop'],
            'stdin · PreToolUse'               => [null, 'PreToolUse', 'pre-tool-use'],
            'stdin · PostToolUse'              => [null, 'PostToolUse', 'post-tool-use'],
            'stdin · Stop'                     => [null, 'Stop', 'stop'],
            'stdin · an event with no shape'   => [null, 'SubagentStop', 'stop'],
            'empty option · stdin PreToolUse'  => ['', 'PreToolUse', 'pre-tool-use'],
            'option wins · stop over PreToolUse' => ['stop', 'PreToolUse', 'stop'],
            'option wins · pre over PostToolUse' => ['pre-tool-use', 'PostToolUse', 'pre-tool-use'],
            'option wins · post over Stop'     => ['post-tool-use', 'Stop', 'post-tool-use'],
        ];
    }

    /**
     * Factor table: factors-agent-hook.md, `--agent`, table C.
     *
     * @return array<string, array{0: array<string, mixed>, 1: ?string, 2: ?string}>
     */
    public function agentCases(): array
    {
        $refused = "<error>--agent expects one of: claude, copilot, codex, gemini, cursor; got '%s'.</error>";

        return [
            'absent'                => [[], 'claude', null],
            'empty'                 => [['agent' => ''], 'claude', null],
            'claude'                => [['agent' => 'claude'], 'claude', null],
            'copilot'               => [['agent' => 'copilot'], 'copilot', null],
            'codex'                 => [['agent' => 'codex'], 'codex', null],
            'gemini'                => [['agent' => 'gemini'], 'gemini', null],
            'cursor'                => [['agent' => 'cursor'], 'cursor', null],
            'capitalised'           => [['agent' => 'Claude'], null, sprintf($refused, 'Claude')],
            'product name'          => [['agent' => 'copilot-cli'], null, sprintf($refused, 'copilot-cli')],
            'new name of an agent' => [['agent' => 'grok'], null, sprintf($refused, 'grok')],
            'with another format'  => [['agent' => 'cursor', 'format' => 'json'], null, '<error>--agent only applies to --format=agent-hook.</error>'],
        ];
    }

    /**
     * @test
     * @dataProvider agentCases
     * @param array<string, mixed> $options
     */
    public function the_agent_is_one_of_the_five_and_only_with_the_hook_format(array $options, ?string $agent, ?string $error): void
    {
        $double = $this->command(['hook-input' => true] + $options, $this->event(null));

        $result = $double->call();

        $this->assertSame($agent, $result['agent'] ?? null);
        $this->assertSame($error === null ? [] : [$error], array_values(array_filter(
            $double->errLines,
            function (string $line): bool {
                return strpos($line, '--agent') !== false;
            }
        )));
        if ($error !== null) {
            $this->assertSame(0, $double->stdin->reads, 'A refused agent must not read stdin.');
        }
    }

    /** @test A Codex patch that touches two files checks both, by their canonical paths. */
    public function every_file_of_a_codex_patch_enters_the_input_set(): void
    {
        $second = $this->dir . '/second.php';
        file_put_contents($second, '<?php');
        $patch = "*** Begin Patch\n*** Update File: $this->existingFile\n*** Update File: $second\n"
            . "*** Add File: $this->missingFile\n*** End Patch";
        $double = $this->command(
            ['hook-input' => true, 'agent' => 'codex'],
            (string) json_encode(['hook_event_name' => 'PostToolUse', 'tool_input' => ['command' => $patch]])
        );

        $this->assertSame(['event' => 'post-tool-use', 'silent' => false, 'agent' => 'codex'], $double->call());
        $files = $double->files();
        $this->assertNotNull($files);
        $this->assertSame($this->slashed([realpath($this->existingFile), realpath($second)]), $files->getValid());
        $this->assertSame(2, $files->getTotalProvided());
    }
}
