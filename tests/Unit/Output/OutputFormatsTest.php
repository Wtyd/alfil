<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\OutputFormats;

class OutputFormatsTest extends UnitTestCase
{
    /** @test claude-code is accepted by --format but is not a report-file target. */
    function claude_code_is_supported_but_not_structured()
    {
        $this->assertContains('claude-code', OutputFormats::SUPPORTED);
        $this->assertNotContains('claude-code', OutputFormats::STRUCTURED);
    }

    /**
     * @test claude-code always exits 0 (the stop-hook JSON only takes effect on exit 0);
     *       every other format keeps the success?0:1 mapping.
     * @dataProvider exitCodeCases
     */
    function exit_code_for_maps_format_and_outcome(string $format, bool $success, int $expected)
    {
        $this->assertSame($expected, OutputFormats::exitCodeFor($format, $success));
    }

    /** @return array<string, array{0: string, 1: bool, 2: int}> */
    public function exitCodeCases(): array
    {
        return [
            'claude-code pass'  => ['claude-code', true, 0],
            'claude-code fail'  => ['claude-code', false, 0],
            'agent-hook pass'   => ['agent-hook', true, 0],
            'agent-hook fail'   => ['agent-hook', false, 0],
            'text pass'         => ['text', true, 0],
            'text fail'         => ['text', false, 1],
            'json pass'         => ['json', true, 0],
            'json fail'         => ['json', false, 1],
            'empty (default) fail' => ['', false, 1],
        ];
    }

    /**
     * @test The agent stop-hook protocol has two spellings and they are the same
     *       format everywhere a decision hangs on it: both are accepted by --format,
     *       neither is a report-file target, both keep stdout clean and both exit 0
     *       on a failed run.
     * @dataProvider agentHookSpellings
     */
    function both_spellings_of_the_agent_hook_format_behave_alike(string $format)
    {
        $this->assertTrue(OutputFormats::isAgentHook($format));
        $this->assertContains($format, OutputFormats::SUPPORTED);
        $this->assertNotContains($format, OutputFormats::STRUCTURED);
        $this->assertNotContains($format, OutputFormats::DIAGNOSTIC);
        $this->assertTrue(OutputFormats::hasCleanStdout($format));
        $this->assertSame(0, OutputFormats::exitCodeFor($format, false));
    }

    /** @return array<string, array{0: string}> */
    public function agentHookSpellings(): array
    {
        return [
            'documented name' => ['agent-hook'],
            'original name'   => ['claude-code'],
        ];
    }

    /**
     * @test Only the two exact spellings are the agent stop-hook format. A near
     *       miss must not exit 0 on a failed run: it would silence the failure
     *       without printing the block the agent acts on.
     * @dataProvider notAgentHookFormats
     */
    function anything_else_is_not_the_agent_hook_format(string $format, bool $cleanStdout)
    {
        $this->assertFalse(OutputFormats::isAgentHook($format));
        $this->assertSame($cleanStdout, OutputFormats::hasCleanStdout($format));
        $this->assertSame(1, OutputFormats::exitCodeFor($format, false));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public function notAgentHookFormats(): array
    {
        return [
            'upper case'          => ['Agent-Hook', false],
            'underscore'          => ['agent_hook', false],
            'no separator'        => ['agenthook', false],
            'trailing space'      => ['agent-hook ', false],
            'leading space'       => [' claude-code', false],
            'prefix of the alias' => ['claude', false],
            'both names joined'   => ['agent-hook,claude-code', false],
            'empty (default)'     => ['', false],
            'text'                => ['text', false],
            'json'                => ['json', true],
            'junit'               => ['junit', true],
            'sarif'               => ['sarif', true],
            'codeclimate'         => ['codeclimate', true],
        ];
    }

    /** @test The --format list an unknown value is answered with names the documented spelling first. */
    function supported_lists_the_documented_name_before_the_original_one()
    {
        $this->assertSame(
            ['text', 'json', 'junit', 'sarif', 'codeclimate', 'agent-hook', 'claude-code'],
            OutputFormats::SUPPORTED
        );
    }
}
