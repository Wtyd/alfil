<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Output\AgentHookPayload;

/**
 * Factor table: factors-agent-hook.md, `--agent`, table A. Only the claude
 * rows, and copilot's stop, have been run against the real agent.
 */
class AgentHookPayloadTest extends TestCase
{
    public function shapes(): array
    {
        $block = ['decision' => 'block', 'reason' => 'R'];
        $claudePre = ['hookSpecificOutput' => [
            'hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => 'R',
        ]
        ];

        return [
            'claude stop'   => ['claude', 'stop', $block],
            'claude pre'    => ['claude', 'pre-tool-use', $claudePre],
            'claude post'   => ['claude', 'post-tool-use', $block],
            'copilot stop'  => ['copilot', 'stop', $block],
            'copilot pre'   => ['copilot', 'pre-tool-use', ['permissionDecision' => 'deny', 'permissionDecisionReason' => 'R']],
            'copilot post'  => ['copilot', 'post-tool-use', ['additionalContext' => 'R']],
            'codex stop'    => ['codex', 'stop', $block],
            'codex pre'     => ['codex', 'pre-tool-use', $claudePre],
            'codex post'    => ['codex', 'post-tool-use', ['hookSpecificOutput' => ['hookEventName' => 'PostToolUse', 'additionalContext' => 'R']]],
            'gemini stop'   => ['gemini', 'stop', ['decision' => 'deny', 'reason' => 'R']],
            'gemini pre'    => ['gemini', 'pre-tool-use', ['decision' => 'deny', 'reason' => 'R']],
            'gemini post'   => ['gemini', 'post-tool-use', ['hookSpecificOutput' => ['additionalContext' => 'R']]],
            'cursor stop'   => ['cursor', 'stop', ['followup_message' => 'R']],
            'cursor pre'    => ['cursor', 'pre-tool-use', [
                'permission' => 'deny',
                'user_message' => 'Alfil: the QA checks failed; the agent has the details.',
                'agent_message' => 'R',
            ]
            ],
            'cursor post'   => ['cursor', 'post-tool-use', ['additional_context' => 'R']],
        ];
    }

    /**
     * @test
     * @dataProvider shapes
     */
    public function each_agent_gets_the_answer_its_reference_documents(string $agent, string $event, array $expected): void
    {
        $this->assertSame($expected, AgentHookPayload::shape($agent, $event, 'R'));
    }
}
