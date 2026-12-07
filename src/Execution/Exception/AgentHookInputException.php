<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution\Exception;

use RuntimeException;
use Wtyd\Alfil\Exception\AlfilExceptionInterface;

/**
 * Thrown when `--hook-input` finds something on stdin that is not the hook
 * event of an AI agent. It is an invocation error: the command was wired to a
 * hook that does not send one, and running as if nothing had been asked would
 * hide that.
 */
class AgentHookInputException extends RuntimeException implements AlfilExceptionInterface
{
    public static function emptyInput(): self
    {
        return new self("--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty.");
    }

    public static function notAnObject(): self
    {
        return new self(
            "--hook-input expects the agent's hook event as a JSON object on stdin; what arrived is not one."
        );
    }
}
