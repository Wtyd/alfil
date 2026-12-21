<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution;

use stdClass;
use Wtyd\Alfil\Execution\Exception\AgentHookInputException;
use Wtyd\Alfil\Output\RenderOptions;

/**
 * The hook event an AI agent writes to the command's stdin (`--hook-input`).
 *
 * Three things matter and nothing else is read, each where the agent puts it
 * (`--agent`, Claude Code by default):
 *
 *  - whether the agent is already continuing because a stop hook blocked it —
 *    blocking again is how a turn loops: `stop_hook_active`, or Cursor's
 *    `loop_count`;
 *  - the files the tool call touched: `tool_input.file_path`, Copilot's
 *    `toolArgs`, Cursor's top-level `file_path`, or the file headers of a
 *    Codex patch, which may name several;
 *  - `hook_event_name` — which event fired, under the agent's own names.
 *
 * The input comes from another program, so each field counts only in the exact
 * type the protocol documents. A value that is almost right (`"true"`, a
 * number where a path goes) is treated as absent rather than interpreted, and
 * the keys of one agent are never read for another.
 */
final class AgentHookInput
{
    private const CLAUDE_EVENTS = [
        'Stop'        => RenderOptions::HOOK_EVENT_STOP,
        'PreToolUse'  => RenderOptions::HOOK_EVENT_PRE_TOOL_USE,
        'PostToolUse' => RenderOptions::HOOK_EVENT_POST_TOOL_USE,
    ];

    /** Copilot sends the name only on hooks configured in PascalCase, and then Claude's names. */
    private const EVENTS = [
        RenderOptions::AGENT_CLAUDE  => self::CLAUDE_EVENTS,
        RenderOptions::AGENT_COPILOT => self::CLAUDE_EVENTS,
        RenderOptions::AGENT_CODEX   => self::CLAUDE_EVENTS,
        RenderOptions::AGENT_GEMINI  => [
            'AfterAgent' => RenderOptions::HOOK_EVENT_STOP,
            'BeforeTool' => RenderOptions::HOOK_EVENT_PRE_TOOL_USE,
            'AfterTool'  => RenderOptions::HOOK_EVENT_POST_TOOL_USE,
        ],
        RenderOptions::AGENT_CURSOR  => [
            'stop'        => RenderOptions::HOOK_EVENT_STOP,
            'preToolUse'  => RenderOptions::HOOK_EVENT_PRE_TOOL_USE,
            'postToolUse' => RenderOptions::HOOK_EVENT_POST_TOOL_USE,
        ],
    ];

    /** The lines of a Codex patch that name a file the patch leaves on disk. */
    private const PATCH_FILE = '/^\*\*\* (?:Add File|Update File|Move to): (.+)$/m';

    private bool $stopHookActive;

    private ?string $hookEvent;

    /** @var string[] */
    private array $filePaths;

    /** @param string[] $filePaths */
    private function __construct(bool $stopHookActive, ?string $hookEvent, array $filePaths)
    {
        $this->stopHookActive = $stopHookActive;
        $this->hookEvent = $hookEvent;
        $this->filePaths = $filePaths;
    }

    /**
     * @throws AgentHookInputException when the text is empty or is not a JSON object.
     */
    public static function fromJson(string $json, string $agent = RenderOptions::AGENT_CLAUDE): self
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
            self::isContinuation($event, $agent),
            self::hookEventOf($event, $agent),
            self::filePathsOf($event, $agent)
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
     * The paths exactly as the agent sent them — a comma or a space belongs to
     * the name — or none when the event names no file.
     *
     * @return string[]
     */
    public function getFilePaths(): array
    {
        return $this->filePaths;
    }

    private static function isContinuation(stdClass $event, string $agent): bool
    {
        if ($agent === RenderOptions::AGENT_CURSOR) {
            $count = $event->loop_count ?? null;
            return is_int($count) && $count > 0;
        }

        return ($event->stop_hook_active ?? null) === true;
    }

    private static function hookEventOf(stdClass $event, string $agent): ?string
    {
        $name = $event->hook_event_name ?? null;
        $events = self::EVENTS[$agent] ?? self::CLAUDE_EVENTS;

        return is_string($name) ? ($events[$name] ?? null) : null;
    }

    /** @return string[] */
    private static function filePathsOf(stdClass $event, string $agent): array
    {
        $toolInput = $event->tool_input ?? null;
        $toolInput = $toolInput instanceof stdClass ? $toolInput : new stdClass();

        switch ($agent) {
            case RenderOptions::AGENT_CODEX:
                return self::patchPaths($toolInput->command ?? null);
            case RenderOptions::AGENT_COPILOT:
                $candidates = [$toolInput->file_path ?? null, $toolInput->path ?? null];
                $toolArgs = self::toolArgs($event->toolArgs ?? null);
                $candidates[] = $toolArgs->path ?? null;
                $candidates[] = $toolArgs->file_path ?? null;
                break;
            case RenderOptions::AGENT_CURSOR:
                $candidates = [$event->file_path ?? null, $toolInput->file_path ?? null];
                break;
            default:
                $candidates = [$toolInput->file_path ?? null];
        }

        foreach ($candidates as $candidate) {
            if (self::isPath($candidate)) {
                return [$candidate];
            }
        }
        return [];
    }

    /**
     * Copilot sends `toolArgs` as an object or as a JSON string.
     *
     * @param mixed $toolArgs
     */
    private static function toolArgs($toolArgs): stdClass
    {
        if (is_string($toolArgs)) {
            $toolArgs = json_decode($toolArgs);
        }

        return $toolArgs instanceof stdClass ? $toolArgs : new stdClass();
    }

    /**
     * @param mixed $command
     * @return string[]
     */
    private static function patchPaths($command): array
    {
        if (!is_string($command) || preg_match_all(self::PATCH_FILE, $command, $matches) === 0) {
            return [];
        }

        $paths = array_filter(array_map('rtrim', $matches[1]), function (string $path): bool {
            return $path !== '' && strpos($path, "\0") === false;
        });

        return array_values(array_unique($paths));
    }

    /**
     * @param mixed $path
     * @phpstan-assert-if-true string $path
     */
    private static function isPath($path): bool
    {
        return is_string($path) && $path !== '' && strpos($path, "\0") === false;
    }
}
