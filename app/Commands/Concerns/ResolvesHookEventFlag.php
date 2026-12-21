<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands\Concerns;

use Wtyd\Alfil\Output\OutputFormats;
use Wtyd\Alfil\Output\RenderOptions;

/**
 * Reads `--hook-event`: the agent event the hook runs on, which decides the
 * shape of the `--format=agent-hook` payload. Absent or empty means the event
 * the agent's hook input named (`--hook-input`), and `stop` when there is none.
 *
 * A value that is not an event, or an event given with a format that has no
 * hook payload to shape, is an error and not a warning: the command runs
 * inside an agent hook, where nobody reads a warning, and falling back would
 * print the very shape the option was written to avoid.
 *
 * Usage from a command:
 *   $hookEvent = $this->resolveHookEventFlag(); // null when refused (already reported)
 */
trait ResolvesHookEventFlag
{
    private function resolveHookEventFlag(?string $eventOfHookInput = null): ?string
    {
        $raw = $this->hasOption('hook-event') ? $this->option('hook-event') : null;
        if ($raw === null || $raw === '') {
            return $eventOfHookInput ?? RenderOptions::HOOK_EVENT_STOP;
        }

        $event = strval($raw);
        if (!in_array($event, RenderOptions::HOOK_EVENTS, true)) {
            $valid = implode(', ', RenderOptions::HOOK_EVENTS);
            $this->getOutput()->getErrorStyle()->writeln(
                "<error>--hook-event expects one of: $valid; got '$event'.</error>"
            );
            return null;
        }

        if (!OutputFormats::isAgentHook(strval($this->option('format')))) {
            $this->getOutput()->getErrorStyle()->writeln(
                '<error>--hook-event only applies to --format=agent-hook.</error>'
            );
            return null;
        }

        return $event;
    }

    /**
     * `--agent`: whose hook protocol the payload and `--hook-input` follow.
     * Absent or empty is Claude Code, the protocol of 4.1. Refused like
     * `--hook-event`, for the same reason: inside a hook nobody reads a warning.
     */
    private function resolveAgentFlag(): ?string
    {
        $raw = $this->hasOption('agent') ? $this->option('agent') : null;
        if ($raw === null || $raw === '') {
            return RenderOptions::AGENT_CLAUDE;
        }

        $agent = strval($raw);
        if (!in_array($agent, RenderOptions::AGENTS, true)) {
            $valid = implode(', ', RenderOptions::AGENTS);
            $this->getOutput()->getErrorStyle()->writeln("<error>--agent expects one of: $valid; got '$agent'.</error>");
            return null;
        }

        if (!OutputFormats::isAgentHook(strval($this->option('format')))) {
            $this->getOutput()->getErrorStyle()->writeln('<error>--agent only applies to --format=agent-hook.</error>');
            return null;
        }

        return $agent;
    }
}
