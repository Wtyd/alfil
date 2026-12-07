<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Tests\Utils\TestCase\UnitTestCase;

/**
 * `--hook-event` picks the shape of the agent-hook payload. Two things can make
 * it impossible to honour — a value that is not an event, and a format that is
 * not the agent hook — and both are refused: inside a hook nobody reads a
 * warning, and a fallback would print, without a word, the very shape the
 * option was written to avoid.
 *
 * Factor table: tests/Unit/Output/factors-agent-hook.md.
 */
class ResolvesHookEventFlagTest extends UnitTestCase
{
    private const NOT_AN_EVENT = "<error>--hook-event expects one of: stop, pre-tool-use, post-tool-use; got '%s'.</error>";
    private const NOT_THE_FORMAT = '<error>--hook-event only applies to --format=agent-hook.</error>';

    /**
     * @test
     * @dataProvider honouredCases
     *
     * @param array<string, mixed> $options
     */
    public function it_resolves_the_event_when_it_can_be_honoured(array $options, string $expected): void
    {
        $double = new ResolvesHookEventFlagCommandDouble();
        $double->options = $options;

        $this->assertSame($expected, $double->call());
        $this->assertSame([], $double->errLines);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public function honouredCases(): array
    {
        return [
            // Absent or empty: the flag was not used, whatever the format is.
            'option not declared'               => [['format' => 'agent-hook'], 'stop'],
            'absent · agent-hook'               => [['format' => 'agent-hook', 'hook-event' => null], 'stop'],
            'absent · text'                     => [['format' => 'text', 'hook-event' => null], 'stop'],
            'absent · no format'                => [['format' => null, 'hook-event' => null], 'stop'],
            'absent · json'                     => [['format' => 'json', 'hook-event' => null], 'stop'],
            'empty · agent-hook'                => [['format' => 'agent-hook', 'hook-event' => ''], 'stop'],
            'empty · json'                      => [['format' => 'json', 'hook-event' => ''], 'stop'],
            // Every event, under both spellings of the format.
            'stop · agent-hook'                 => [['format' => 'agent-hook', 'hook-event' => 'stop'], 'stop'],
            'pre-tool-use · agent-hook'         => [['format' => 'agent-hook', 'hook-event' => 'pre-tool-use'], 'pre-tool-use'],
            'post-tool-use · agent-hook'        => [['format' => 'agent-hook', 'hook-event' => 'post-tool-use'], 'post-tool-use'],
            'stop · claude-code'                => [['format' => 'claude-code', 'hook-event' => 'stop'], 'stop'],
            'pre-tool-use · claude-code'        => [['format' => 'claude-code', 'hook-event' => 'pre-tool-use'], 'pre-tool-use'],
            'post-tool-use · claude-code'       => [['format' => 'claude-code', 'hook-event' => 'post-tool-use'], 'post-tool-use'],
        ];
    }

    /**
     * @test
     * @dataProvider hookInputCases
     *
     * The event the agent's hook input named fills in for an option that was
     * not typed, and never overrides one that was.
     *
     * @param mixed $option
     */
    public function the_event_of_the_hook_input_applies_only_when_the_option_was_not_typed(
        $option,
        ?string $eventOfHookInput,
        string $expected
    ): void {
        $double = new ResolvesHookEventFlagCommandDouble();
        $double->options = ['format' => 'agent-hook', 'hook-event' => $option];

        $this->assertSame($expected, $double->call($eventOfHookInput));
        $this->assertSame([], $double->errLines);
    }

    /**
     * @return array<string, array{0: mixed, 1: ?string, 2: string}>
     */
    public function hookInputCases(): array
    {
        return [
            'absent · no hook input'            => [null, null, 'stop'],
            'absent · hook input pre-tool-use'  => [null, 'pre-tool-use', 'pre-tool-use'],
            'absent · hook input post-tool-use' => [null, 'post-tool-use', 'post-tool-use'],
            'empty · hook input pre-tool-use'   => ['', 'pre-tool-use', 'pre-tool-use'],
            'stop typed · hook input pre'       => ['stop', 'pre-tool-use', 'stop'],
            'pre typed · hook input post'       => ['pre-tool-use', 'post-tool-use', 'pre-tool-use'],
            'post typed · hook input stop'      => ['post-tool-use', 'stop', 'post-tool-use'],
        ];
    }

    /** @test A typed value that is not an event is refused whatever the hook input named. */
    public function an_invalid_typed_event_is_not_rescued_by_the_hook_input(): void
    {
        $double = new ResolvesHookEventFlagCommandDouble();
        $double->options = ['format' => 'agent-hook', 'hook-event' => 'PreToolUse'];

        $this->assertNull($double->call('pre-tool-use'));
        $this->assertSame([sprintf(self::NOT_AN_EVENT, 'PreToolUse')], $double->errLines);
    }

    /**
     * @test
     * @dataProvider refusedCases
     *
     * @param array<string, mixed> $options
     */
    public function it_refuses_an_event_it_cannot_honour_and_says_why(array $options, string $expectedError): void
    {
        $double = new ResolvesHookEventFlagCommandDouble();
        $double->options = $options;

        $this->assertNull($double->call());
        $this->assertSame([$expectedError], $double->errLines);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public function refusedCases(): array
    {
        $cases = [];

        // Not an event. The value is the problem, so it is the one reported even
        // when the format is wrong as well.
        $nearMisses = [
            'the agent\'s own name' => 'PreToolUse',
            'underscores'           => 'pre_tool_use',
            'no separators'         => 'pretooluse',
            'upper case'            => 'Stop',
            'leading space'         => ' stop',
            'two events'            => 'stop,pre-tool-use',
            'unrelated word'        => 'commit',
        ];
        foreach ($nearMisses as $label => $value) {
            $cases["not an event ($label) · agent-hook"] = [
                ['format' => 'agent-hook', 'hook-event' => $value],
                sprintf(self::NOT_AN_EVENT, $value),
            ];
        }
        $cases['not an event · wrong format too'] = [
            ['format' => 'json', 'hook-event' => 'PreToolUse'],
            sprintf(self::NOT_AN_EVENT, 'PreToolUse'),
        ];

        // A real event, under a format that has no hook payload to shape.
        $otherFormats = [
            'no format'          => null,
            'empty format'       => '',
            'text'               => 'text',
            'json'               => 'json',
            'junit'              => 'junit',
            'unknown format'     => 'csv',
            'near-miss format'   => 'agent_hook',
        ];
        foreach ($otherFormats as $label => $format) {
            foreach (['stop', 'pre-tool-use', 'post-tool-use'] as $event) {
                $cases["$event · $label"] = [['format' => $format, 'hook-event' => $event], self::NOT_THE_FORMAT];
            }
        }

        return $cases;
    }
}
