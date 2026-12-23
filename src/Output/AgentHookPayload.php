<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

/**
 * The answer each agent reads from a hook that stops it, by event. Taken from
 * each agent's hook reference (December 2026). Run against the real agent:
 * every shape of Claude Code and Codex CLI (0.180.0), and Copilot CLI's stop.
 *
 * After a tool, Codex and Gemini replace the tool's result with a blocking
 * decision, so the agent would think its edit failed: they get the context
 * field instead, which keeps the result and adds the reason next to it.
 */
final class AgentHookPayload
{
    /** @return array<string, mixed> */
    public static function shape(string $agent, string $event, string $reason): array
    {
        switch ($agent) {
            case RenderOptions::AGENT_COPILOT:
                return self::copilot($event, $reason);
            case RenderOptions::AGENT_CODEX:
                return self::codex($event, $reason);
            case RenderOptions::AGENT_GEMINI:
                return self::gemini($event, $reason);
            case RenderOptions::AGENT_CURSOR:
                return self::cursor($event, $reason);
            default:
                return self::claude($event, $reason);
        }
    }

    /** @return array<string, mixed> */
    private static function claude(string $event, string $reason): array
    {
        if ($event === RenderOptions::HOOK_EVENT_PRE_TOOL_USE) {
            return ['hookSpecificOutput' => [
                'hookEventName'            => 'PreToolUse',
                'permissionDecision'       => 'deny',
                'permissionDecisionReason' => $reason,
            ]
            ];
        }

        return ['decision' => 'block', 'reason' => $reason];
    }

    /** @return array<string, mixed> */
    private static function copilot(string $event, string $reason): array
    {
        switch ($event) {
            case RenderOptions::HOOK_EVENT_PRE_TOOL_USE:
                return ['permissionDecision' => 'deny', 'permissionDecisionReason' => $reason];
            case RenderOptions::HOOK_EVENT_POST_TOOL_USE:
                return ['additionalContext' => $reason];
            default:
                return ['decision' => 'block', 'reason' => $reason];
        }
    }

    /** @return array<string, mixed> */
    private static function codex(string $event, string $reason): array
    {
        if ($event === RenderOptions::HOOK_EVENT_POST_TOOL_USE) {
            return ['hookSpecificOutput' => ['hookEventName' => 'PostToolUse', 'additionalContext' => $reason]];
        }

        return self::claude($event, $reason);
    }

    /** @return array<string, mixed> */
    private static function gemini(string $event, string $reason): array
    {
        if ($event === RenderOptions::HOOK_EVENT_POST_TOOL_USE) {
            return ['hookSpecificOutput' => ['additionalContext' => $reason]];
        }

        return ['decision' => 'deny', 'reason' => $reason];
    }

    /** @return array<string, mixed> */
    private static function cursor(string $event, string $reason): array
    {
        switch ($event) {
            case RenderOptions::HOOK_EVENT_PRE_TOOL_USE:
                return [
                    'permission'    => 'deny',
                    'user_message'  => 'Alfil: the QA checks failed; the agent has the details.',
                    'agent_message' => $reason,
                ];
            case RenderOptions::HOOK_EVENT_POST_TOOL_USE:
                return ['additional_context' => $reason];
            default:
                return ['followup_message' => $reason];
        }
    }
}
