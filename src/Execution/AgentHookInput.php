<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution;

use stdClass;
use Wtyd\Alfil\Execution\Exception\AgentHookInputException;
use Wtyd\Alfil\Output\RenderOptions;

/**
 * The hook event an AI agent writes to the command's stdin (`--hook-input`).
 *
 * Three fields matter and nothing else is read:
 *
 *  - `stop_hook_active` — the agent is already continuing because a stop hook
 *    blocked it; blocking again is how a turn loops.
 *  - `tool_input.file_path` — the file of an Edit/Write tool call.
 *  - `hook_event_name` — which event fired, when it is one the `agent-hook`
 *    format has a shape for.
 *
 * The input comes from another program, so each field counts only in the exact
 * type the protocol documents. A value that is almost right (`"true"`, a
 * number where a path goes) is treated as absent rather than interpreted.
 */
final class AgentHookInput
{
    private const EVENTS = [
        'Stop'        => RenderOptions::HOOK_EVENT_STOP,
        'PreToolUse'  => RenderOptions::HOOK_EVENT_PRE_TOOL_USE,
        'PostToolUse' => RenderOptions::HOOK_EVENT_POST_TOOL_USE,
    ];

    private bool $stopHookActive;

    private ?string $hookEvent;

    private ?string $filePath;

    private function __construct(bool $stopHookActive, ?string $hookEvent, ?string $filePath)
    {
        $this->stopHookActive = $stopHookActive;
        $this->hookEvent = $hookEvent;
        $this->filePath = $filePath;
    }

    /**
     * @throws AgentHookInputException when the text is empty or is not a JSON object.
     */
    public static function fromJson(string $json): self
    {
        if (trim($json) === '') {
            throw AgentHookInputException::emptyInput();
        }

        // Decoded to objects, not arrays: as arrays `[]` and `{}` are the same
        // value, and a list is not an event.
        $event = json_decode($json);
        if (!$event instanceof stdClass) {
            throw AgentHookInputException::notAnObject();
        }

        return new self(
            ($event->stop_hook_active ?? null) === true,
            self::hookEventOf($event),
            self::filePathOf($event)
        );
    }

    public function isStopHookActive(): bool
    {
        return $this->stopHookActive;
    }

    /**
     * One of {@see RenderOptions::HOOK_EVENTS}, or null when the event is absent
     * or is one the format has no shape of its own for.
     */
    public function getHookEvent(): ?string
    {
        return $this->hookEvent;
    }

    /**
     * The path exactly as the agent sent it — a comma or a space belongs to the
     * name — or null when the event names no file.
     */
    public function getFilePath(): ?string
    {
        return $this->filePath;
    }

    private static function hookEventOf(stdClass $event): ?string
    {
        $name = $event->hook_event_name ?? null;

        return is_string($name) ? (self::EVENTS[$name] ?? null) : null;
    }

    private static function filePathOf(stdClass $event): ?string
    {
        $toolInput = $event->tool_input ?? null;
        if (!$toolInput instanceof stdClass) {
            return null;
        }

        $path = $toolInput->file_path ?? null;
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return null;
        }

        return $path;
    }
}
