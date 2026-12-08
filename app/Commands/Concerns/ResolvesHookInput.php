<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands\Concerns;

use Wtyd\Alfil\Execution\AgentHookInput;
use Wtyd\Alfil\Execution\Exception\AgentHookInputException;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Output\OutputFormats;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * Reads `--hook-input`: the hook event an AI agent pipes to the command, and
 * what the run does with it.
 *
 *  - `stop_hook_active: true` → nothing runs: the agent already had its block.
 *  - `tool_input.file_path`   → the run checks that file, as `--files=<path>`
 *    would, under its canonical path (symlinks and `..` resolved); a path
 *    that is not a file on disk leaves nothing to run.
 *  - `hook_event_name`        → the event, when `--hook-event` was not typed.
 *
 * What is typed wins over what the event carries: a `--files`, `--files-from`
 * or `--fast*` on the command line is the set that runs, and an explicit
 * `--hook-event` is the event. Stdin is read only when the option is present.
 *
 * Consumer commands must also use {@see ResolvesHookEventFlag} and
 * {@see AssertsExecutionModeFlagsExclusive}.
 *
 * Usage from a command:
 *   $agentHook = $this->resolveAgentHook(); // null when refused (already reported)
 *   if ($agentHook['silent']) { return 0; } // nothing to run, nothing to say
 */
trait ResolvesHookInput
{
    /** The file of the hook event, when it is what defines the input set of the run. */
    private ?string $hookInputFile = null;

    /**
     * @return array{event: string, silent: bool}|null
     */
    private function resolveAgentHook(): ?array
    {
        $input = null;
        if ($this->hasOption('hook-input') && $this->option('hook-input')) {
            $input = $this->readHookInput();
            if ($input === null) {
                return null;
            }
        }

        // The event is validated before the silence below: a broken invocation
        // is reported even on the run that would have let the agent go.
        $event = $this->resolveHookEventFlag($input !== null ? $input->getHookEvent() : null);
        if ($event === null) {
            return null;
        }

        return ['event' => $event, 'silent' => $input !== null && $this->leavesNothingToRun($input)];
    }

    /**
     * The input set of the run when the hook event defines it; null otherwise.
     * Built directly rather than through `--files`, whose value is a
     * comma-separated list: a comma in the file name is part of the name.
     */
    private function hookInputFiles(): ?InputFilesResolution
    {
        if ($this->hookInputFile === null) {
            return null;
        }

        return new InputFilesResolution(
            InputFilesResolution::SOURCE_CLI,
            null,
            [$this->hookInputFile],
            [],
            [],
            [],
            1
        );
    }

    private function readHookInput(): ?AgentHookInput
    {
        if (!OutputFormats::isAgentHook(strval($this->option('format')))) {
            $this->getOutput()->getErrorStyle()->writeln(
                '<error>--hook-input only applies to --format=agent-hook.</error>'
            );
            return null;
        }

        try {
            return AgentHookInput::fromJson($this->getLaravel()->make(StdinReader::class)->read());
        } catch (AgentHookInputException $e) {
            $this->getOutput()->getErrorStyle()->writeln('<error>' . $e->getMessage() . '</error>');
            return null;
        }
    }

    private function leavesNothingToRun(AgentHookInput $input): bool
    {
        if ($input->isStopHookActive()) {
            return true;
        }

        $file = $input->getFilePath();
        if ($file === null || $this->inputSetIsTypedOnTheCommandLine()) {
            return false;
        }

        // The canonical path, not the name as sent: the agent may reach the
        // project through a symlink or put `..` in the path, while job paths
        // are matched against the physical working directory. realpath() is
        // false for a file that is not there yet (a PreToolUse on a Write).
        $canonical = realpath($file);
        if ($canonical === false || !is_file($canonical)) {
            return true;
        }

        $this->hookInputFile = $canonical;

        return false;
    }

    private function inputSetIsTypedOnTheCommandLine(): bool
    {
        if ($this->resolveInvocationModeFromCli() !== null) {
            return true;
        }

        foreach (['files', 'files-from'] as $option) {
            $value = $this->option($option);
            if (is_string($value) && $value !== '') {
                return true;
            }
        }

        return false;
    }
}
