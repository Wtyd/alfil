<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

/**
 * Pre-resolved inputs for {@see FlowResultRenderer::applyFormat()} and
 * {@see FlowResultRenderer::renderFormattedResult()}. Built by the Command
 * (or Runner) from the parsed CLI flags. Public properties not readonly by
 * PHP 7.4 compatibility — treat as immutable at the boundary.
 */
class RenderOptions
{
    /** Stats table sort modes (FEAT-4). */
    public const STATS_SORT_EXEC = 'exec';
    public const STATS_SORT_NAME = 'name';
    public const STATS_SORT_TYPE = 'type';
    public const STATS_SORTS = [self::STATS_SORT_EXEC, self::STATS_SORT_NAME, self::STATS_SORT_TYPE];

    /** Agent events the `agent-hook` format can answer (`--hook-event`). */
    public const HOOK_EVENT_STOP = 'stop';
    public const HOOK_EVENT_PRE_TOOL_USE = 'pre-tool-use';
    public const HOOK_EVENT_POST_TOOL_USE = 'post-tool-use';
    public const HOOK_EVENTS = [self::HOOK_EVENT_STOP, self::HOOK_EVENT_PRE_TOOL_USE, self::HOOK_EVENT_POST_TOOL_USE];

    /** Agents whose hook protocol the `agent-hook` format speaks (`--agent`). */
    public const AGENT_CLAUDE = 'claude';
    public const AGENT_COPILOT = 'copilot';
    public const AGENT_CODEX = 'codex';
    public const AGENT_GEMINI = 'gemini';
    public const AGENT_CURSOR = 'cursor';
    public const AGENTS = [self::AGENT_CLAUDE, self::AGENT_COPILOT, self::AGENT_CODEX, self::AGENT_GEMINI, self::AGENT_CURSOR];

    public string $format;

    public ?string $outputPath;

    public bool $noReports;

    public bool $noCI;

    public bool $showProgress;

    /** @var array<string, string> CLI report targets: format ('json'|'junit'|'sarif'|'codeclimate') => path */
    public array $cliReports;

    /** Opt-in runtime diagnostics block in local runs (FEAT-14). Auto-on in CI regardless. */
    public bool $diag;

    /** Stats table sort mode (FEAT-4): one of STATS_SORTS. Default `exec` (completion order). */
    public string $statsSort;

    /** Agent event the `agent-hook` payload is shaped for: one of HOOK_EVENTS. Default `stop`. */
    public string $hookEvent;

    /** Agent whose protocol the `agent-hook` payload follows: one of AGENTS. Default `claude`. */
    public string $agent;

    /**
     * Color off for the progress on stderr: `--no-ansi`, or `NO_COLOR`. Not the
     * decoration of the output, which is also off for a file or a pipe, where
     * the progress of `--show-progress` keeps its color.
     */
    public bool $noColor;

    /**
     * @param array<string, string> $cliReports
     *
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     * @SuppressWarnings(PHPMD.ExcessiveParameterList) A value object: one parameter per CLI option
     *   that shapes the output, all built in one place (BuildsRenderOptions).
     */
    public function __construct(
        string $format,
        ?string $outputPath,
        bool $noReports,
        bool $noCI,
        bool $showProgress,
        array $cliReports,
        bool $diag = false,
        string $statsSort = self::STATS_SORT_EXEC,
        string $hookEvent = self::HOOK_EVENT_STOP,
        string $agent = self::AGENT_CLAUDE,
        bool $noColor = false
    ) {
        $this->format = $format;
        $this->outputPath = $outputPath;
        $this->noReports = $noReports;
        $this->noCI = $noCI;
        $this->showProgress = $showProgress;
        $this->cliReports = $cliReports;
        $this->diag = $diag;
        $this->statsSort = in_array($statsSort, self::STATS_SORTS, true) ? $statsSort : self::STATS_SORT_EXEC;
        $this->hookEvent = $hookEvent;
        $this->agent = $agent;
        $this->noColor = $noColor;
    }
}
