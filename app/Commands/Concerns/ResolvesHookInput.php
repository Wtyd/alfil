<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands\Concerns;

use Wtyd\Alfil\Execution\AgentHookInput;
use Wtyd\Alfil\Execution\Exception\AgentHookInputException;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Output\OutputFormats;
use Wtyd\Alfil\Utils\Platform;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * Reads `--hook-input`: the hook event an AI agent pipes to the command, and
 * what the run does with it.
 *
 *  - the agent already continuing from a stop hook → nothing runs: it had its block.
 *  - the files of the tool call → the run checks them, as `--files` would,
 *    under their canonical paths (symlinks and `..` resolved); paths that are
 *    not files on disk leave nothing to run.
 *  - `hook_event_name` → the event, when `--hook-event` was not typed.
 *
 * Where each agent puts those fields is {@see AgentHookInput}'s business: the
 * agent is `--agent`, Claude Code by default.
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
    /**
     * The files of the hook event, when they are what defines the input set of the run.
     *
     * @var string[]
     */
    private array $hookInputFiles = [];

    /**
     * @return array{event: string, silent: bool, agent: string}|null
     */
    private function resolveAgentHook(): ?array
    {
        $agent = $this->resolveAgentFlag();
        if ($agent === null) {
            return null;
        }

        $input = null;
        if ($this->hasOption('hook-input') && $this->option('hook-input')) {
            $input = $this->readHookInput($agent);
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

        return [
            'event'  => $event,
            'silent' => $input !== null && $this->leavesNothingToRun($input),
            'agent'  => $agent,
        ];
    }

    /**
     * The input set of the run when the hook event defines it; null otherwise.
     * Built directly rather than through `--files`, whose value is a
     * comma-separated list: a comma in the file name is part of the name.
     */
    private function hookInputFiles(): ?InputFilesResolution
    {
        if ($this->hookInputFiles === []) {
            return null;
        }

        return new InputFilesResolution(
            InputFilesResolution::SOURCE_CLI,
            null,
            $this->hookInputFiles,
            [],
            [],
            [],
            count($this->hookInputFiles)
        );
    }

    private function readHookInput(string $agent): ?AgentHookInput
    {
        if (!OutputFormats::isAgentHook(strval($this->option('format')))) {
            $this->getOutput()->getErrorStyle()->writeln(
                '<error>--hook-input only applies to --format=agent-hook.</error>'
            );
            return null;
        }

        try {
            return AgentHookInput::fromJson($this->getLaravel()->make(StdinReader::class)->read(), $agent);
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

        $files = $input->getFilePaths();
        if ($files === [] || $this->inputSetIsTypedOnTheCommandLine()) {
            return false;
        }

        // The canonical path, not the name as sent: the agent may reach the
        // project through a symlink or put `..` in the path, while job paths
        // are matched against the physical working directory. realpath() is
        // false for a file that is not there yet (a PreToolUse on a Write) or
        // no longer is (a Codex patch that moves it).
        $canonical = [];
        foreach ($files as $file) {
            $path = realpath($file);
            if ($path !== false && is_file($path)) {
                // With `/` on Windows too, as `--files` hands its files on: the
                // patterns of `only-files` and `exclude-files` are written with it.
                $canonical[] = Platform::isWindows() ? str_replace('\\', '/', $path) : $path;
            }
        }
        if ($canonical === []) {
            return true;
        }

        $this->hookInputFiles = array_values(array_unique($canonical));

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
