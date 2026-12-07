<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\AgentHookInput;
use Wtyd\Alfil\Execution\Exception\AgentHookInputException;

/**
 * The hook event an AI agent pipes to the command (`--hook-input`). It arrives
 * from another program, so the parser reads three fields and nothing else,
 * each only in the exact type the protocol documents: a value that is almost
 * right is treated as absent, never guessed at.
 *
 * Factor table: tests/Unit/Output/factors-agent-hook.md (section `--hook-input`, table A).
 */
class AgentHookInputTest extends UnitTestCase
{
    private const EMPTY = "--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty.";
    private const NOT_AN_OBJECT = "--hook-input expects the agent's hook event as a JSON object on stdin; "
        . 'what arrived is not one.';

    /**
     * @test
     * @dataProvider unreadableInputs
     */
    public function it_refuses_what_is_not_a_hook_event(string $json, string $expectedMessage): void
    {
        try {
            AgentHookInput::fromJson($json);
            $this->fail('An input that is not a JSON object must be refused');
        } catch (AgentHookInputException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function unreadableInputs(): array
    {
        return [
            'nothing'                   => ['', self::EMPTY],
            'only whitespace'           => ["  \n\t ", self::EMPTY],
            'unclosed object'           => ['{', self::NOT_AN_OBJECT],
            'truncated mid-key'         => ['{"stop_hook_active":', self::NOT_AN_OBJECT],
            'plain text'                => ['nope', self::NOT_AN_OBJECT],
            'object with trailing junk' => ['{"stop_hook_active":true} x', self::NOT_AN_OBJECT],
            // Valid JSON, wrong kind. `[]` is the one a decode-to-array cannot tell from `{}`.
            'empty list'                => ['[]', self::NOT_AN_OBJECT],
            'list'                      => ['[{"stop_hook_active":true}]', self::NOT_AN_OBJECT],
            'string'                    => ['"stop_hook_active"', self::NOT_AN_OBJECT],
            'number'                    => ['42', self::NOT_AN_OBJECT],
            'null'                      => ['null', self::NOT_AN_OBJECT],
            'true'                      => ['true', self::NOT_AN_OBJECT],
        ];
    }

    /**
     * @test
     * @dataProvider stopHookActiveCases
     */
    public function stop_hook_active_counts_only_as_the_boolean_true(string $json, bool $expected): void
    {
        $this->assertSame($expected, AgentHookInput::fromJson($json)->isStopHookActive());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public function stopHookActiveCases(): array
    {
        return [
            'empty object'    => ['{}', false],
            'absent'          => ['{"hook_event_name":"Stop"}', false],
            'true'            => ['{"stop_hook_active":true}', true],
            'false'           => ['{"stop_hook_active":false}', false],
            'the string true' => ['{"stop_hook_active":"true"}', false],
            'one'             => ['{"stop_hook_active":1}', false],
            'null'            => ['{"stop_hook_active":null}', false],
            'nested, not top' => ['{"tool_input":{"stop_hook_active":true}}', false],
            'camelCase key'   => ['{"stopHookActive":true}', false],
        ];
    }

    /**
     * @test
     * @dataProvider hookEventCases
     */
    public function it_maps_the_agent_event_name_to_a_hook_event(string $json, ?string $expected): void
    {
        $this->assertSame($expected, AgentHookInput::fromJson($json)->getHookEvent());
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public function hookEventCases(): array
    {
        return [
            'absent'                 => ['{}', null],
            'Stop'                   => ['{"hook_event_name":"Stop"}', 'stop'],
            'PreToolUse'             => ['{"hook_event_name":"PreToolUse"}', 'pre-tool-use'],
            'PostToolUse'            => ['{"hook_event_name":"PostToolUse"}', 'post-tool-use'],
            'another event'          => ['{"hook_event_name":"SubagentStop"}', null],
            'lower case'             => ['{"hook_event_name":"pretooluse"}', null],
            'already an option name' => ['{"hook_event_name":"pre-tool-use"}', null],
            'trailing space'         => ['{"hook_event_name":"PreToolUse "}', null],
            'empty'                  => ['{"hook_event_name":""}', null],
            'number'                 => ['{"hook_event_name":123}', null],
            'list'                   => ['{"hook_event_name":["PreToolUse"]}', null],
            'camelCase key'          => ['{"hookEventName":"PreToolUse"}', null],
        ];
    }

    /**
     * @test
     * @dataProvider filePathCases
     */
    public function it_reads_the_file_of_the_tool_call_exactly_as_sent(string $json, ?string $expected): void
    {
        $this->assertSame($expected, AgentHookInput::fromJson($json)->getFilePath());
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public function filePathCases(): array
    {
        return [
            'no tool_input'                   => ['{}', null],
            'tool_input is a string'          => ['{"tool_input":"/r/src/A.php"}', null],
            'tool_input is a list'            => ['{"tool_input":["/r/src/A.php"]}', null],
            'tool_input is null'              => ['{"tool_input":null}', null],
            'tool_input without file_path'    => ['{"tool_input":{"command":"ls"}}', null],
            'file_path at the top level'      => ['{"file_path":"/r/src/A.php"}', null],
            'absolute path'                   => ['{"tool_input":{"file_path":"/r/src/A.php"}}', '/r/src/A.php'],
            'relative path'                   => ['{"tool_input":{"file_path":"src/A.php"}}', 'src/A.php'],
            'empty string'                    => ['{"tool_input":{"file_path":""}}', null],
            'number'                          => ['{"tool_input":{"file_path":123}}', null],
            'list'                            => ['{"tool_input":{"file_path":["/r/A.php"]}}', null],
            'null'                            => ['{"tool_input":{"file_path":null}}', null],
            // Kept byte for byte: a comma or a space is part of the name, not a separator.
            'comma, space and non-ASCII'      => ['{"tool_input":{"file_path":"/r/a,b ñ.php"}}', '/r/a,b ñ.php'],
            'surrounding spaces'              => ['{"tool_input":{"file_path":" /r/A.php "}}', ' /r/A.php '],
            'escaped slashes'                 => ['{"tool_input":{"file_path":"\/r\/A.php"}}', '/r/A.php'],
            'windows path'                    => ['{"tool_input":{"file_path":"C:\\\\r\\\\A.php"}}', 'C:\\r\\A.php'],
            // No filesystem call may ever see a NUL byte.
            'NUL byte'                        => ['{"tool_input":{"file_path":"/r/A.php\u0000.txt"}}', null],
        ];
    }

    /** @test The three fields are read independently from one real-shaped event. */
    public function it_reads_a_whole_post_tool_use_event(): void
    {
        $json = <<<'JSON'
{
  "session_id": "abc123",
  "transcript_path": "/home/user/.claude/projects/x/transcript.jsonl",
  "cwd": "/home/user/project",
  "permission_mode": "default",
  "hook_event_name": "PostToolUse",
  "tool_name": "Edit",
  "tool_input": {
    "file_path": "/home/user/project/src/User.php",
    "old_string": "a",
    "new_string": "b",
    "replace_all": false
  },
  "tool_use_id": "toolu_01ABC"
}
JSON;

        $input = AgentHookInput::fromJson($json);

        $this->assertSame(
            ['post-tool-use', '/home/user/project/src/User.php', false],
            [$input->getHookEvent(), $input->getFilePath(), $input->isStopHookActive()]
        );
    }

    /** @test A Stop event that is already a continuation carries no file and no tool. */
    public function it_reads_a_whole_stop_event(): void
    {
        $input = AgentHookInput::fromJson(
            '{"session_id":"abc123","hook_event_name":"Stop","stop_hook_active":true}'
        );

        $this->assertSame(
            ['stop', null, true],
            [$input->getHookEvent(), $input->getFilePath(), $input->isStopHookActive()]
        );
    }
}
