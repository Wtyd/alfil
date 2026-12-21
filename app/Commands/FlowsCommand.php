<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\App\Commands\Concerns\AssertsExecutionModeFlagsExclusive;
use Wtyd\Alfil\App\Commands\Concerns\BuildsRenderOptions;
use Wtyd\Alfil\App\Commands\Concerns\EmitsStderr;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesAllocatorFlag;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesHookEventFlag;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesHookInput;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesInputFiles;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesMemoryBudgetFlags;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesProcessesFlag;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesStatsFlag;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesTimeBudgetFlags;
use Wtyd\Alfil\App\Commands\Concerns\ValidatesUnknownOptionsBeforeDashDash;
use Wtyd\Alfil\App\Commands\Concerns\WarnsAboutXdebug;
use Wtyd\Alfil\Exception\AlfilExceptionInterface;
use Wtyd\Alfil\Execution\FlowsRunner;
use Wtyd\Alfil\Execution\FlowsRunRequest;
use Wtyd\Alfil\Execution\InputFilesResolver;

/**
 * Thin CLI adapter for `githooks flows <name1> <name2> ...`. Phase 2c reduces
 * handle() to pre-flight validation + build DTOs + delegate to
 * {@see FlowsRunner::run()}.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Inherits the surface of the
 *   pre-2c Command (8 concerns + Runner + resolver); the coupling is now
 *   structurally simpler than before.
 */
class FlowsCommand extends Command
{
    use AssertsExecutionModeFlagsExclusive;
    use BuildsRenderOptions;
    use EmitsStderr;
    use ResolvesAllocatorFlag;
    use ResolvesHookEventFlag;
    use ResolvesHookInput;
    use ResolvesInputFiles;
    use ResolvesMemoryBudgetFlags;
    use ResolvesProcessesFlag;
    use ResolvesStatsFlag;
    use ResolvesTimeBudgetFlags;
    use ValidatesUnknownOptionsBeforeDashDash;
    use WarnsAboutXdebug;

    protected $signature = 'flows
                            {names* : One or more flow or meta-flow names}
                            {--fail-fast : Stop on first job failure}
                            {--processes= : Number of parallel processes}
                            {--exclude-jobs= : Comma-separated list of jobs to skip}
                            {--only-jobs= : Comma-separated list of jobs to run (others skipped)}
                            {--format= : Output format (text, json, junit, codeclimate, sarif, agent-hook)}
                            {--hook-event= : With --format=agent-hook: the agent event the hook runs on (stop, pre-tool-use, post-tool-use). Default: stop}
                            {--hook-input : With --format=agent-hook: read the hook event the agent sends (JSON) from stdin. Skips the run when the agent is already continuing from a stop hook, checks only the edited file, and takes the event from it}
                            {--agent= : With --format=agent-hook: the agent that runs the hook, whose protocol the answer and --hook-input follow (claude, copilot, codex, gemini, cursor). Default: claude}
                            {--output= : Write the structured payload to PATH (default: stdout)}
                            {--report-json= : Also write a JSON v2 report to PATH}
                            {--report-junit= : Also write a JUnit XML report to PATH}
                            {--report-sarif= : Also write a SARIF 2.1.0 report to PATH}
                            {--report-codeclimate= : Also write a Code Climate JSON report to PATH}
                            {--no-reports : Ignore the `reports` section from config (--report-* flags still apply)}
                            {--dry-run : Show commands without executing}
                            {--fast : Fast mode — accelerable jobs analyze only staged files instead of full paths}
                            {--fast-branch : Fast-branch mode — accelerable jobs analyze branch diff files instead of full paths}
                            {--fast-dirty : Fast-dirty mode — accelerable jobs analyze the entire working tree (staged, unstaged, and untracked non-ignored files)}
                            {--branch= : Override the detected branch name used to evaluate flow.on rules (single-flow runs only)}
                            {--files= : CSV of files to filter accelerable jobs by (mutually exclusive with --files-from)}
                            {--files-from= : Path to a manifest file with one path per line (mutually exclusive with --files)}
                            {--exclude-pattern= : CSV of glob patterns excluded from --files / --files-from input}
                            {--monitor : Show thread usage report after execution}
                            {--save-history : Persist this run to .alfil/history/ for `profile` (FEAT-5)}
                            {--warn-after= : Warn when total job time (seconds) reaches this threshold}
                            {--fail-after= : Fail when total job time (seconds) reaches this threshold}
                            {--no-time-budget : Disable time-budget evaluation for this run (per-job and flow)}
                            {--memory-warn-above= : Warn when peak simultaneous RSS (MB) crosses this threshold}
                            {--memory-fail-above= : Fail when peak simultaneous RSS (MB) crosses this threshold}
                            {--no-memory-budget : Disable memory-budget evaluation for this run (per-job and flow)}
                            {--allocator= : Resource admission strategy (fifo|greedy)}
                            {--stats : Print a final stats table with peak cores/memory per job and emit the stats block in JSON v2}
                            {--stats-sort= : Sort the --stats table: exec (default, completion order), name, or type. Non-exec adds a # column with the execution order}
                            {--no-ci : Disable auto-detection of CI environment annotations}
                            {--show-progress : Force progress emission on stderr even when not a TTY}
                            {--diag : Print a runtime diagnostics block (CPU/mem/load/CI/version) before running. Auto-on in CI.}
                            {--config= : Path to configuration file}';

    protected $description = 'Execute several flows (or a declarative meta-flow) as a single plan';

    private InputFilesResolver $inputFilesResolver;

    public function __construct(InputFilesResolver $inputFilesResolver)
    {
        parent::__construct();
        $this->ignoreValidationErrors();
        $this->inputFilesResolver = $inputFilesResolver;
    }

    public function handle(): int
    {
        if ($this->inputContainsDashDashSeparator()) {
            $this->error(
                "The 'flows' command does not support the '--' separator. "
                . "Use 'alfil job <name> -- <args>' to forward extra args to a tool."
            );
            return 1;
        }

        if (!$this->assertNoUnknownOptionsBeforeDashDash()) {
            return 1;
        }

        if (!$this->assertExecutionModeFlagsExclusive()) {
            return 1;
        }

        $agentHook = $this->resolveAgentHook();
        if ($agentHook === null) {
            return 1;
        }
        if ($agentHook['silent']) {
            return 0;
        }
        $this->warnAboutXdebug();

        try {
            $request = $this->buildRunRequest();
        } catch (AlfilExceptionInterface $e) {
            $this->emitStderr($e->getMessage());
            return 1;
        }

        // Lazy runner resolution (see FlowCommand) so test container rebinds of
        // FileUtilsInterface reach FlowsRunner's FileUtils at execution time.
        return $this->getLaravel()->make(FlowsRunner::class)
            ->run($request, $this->output, $this->buildRenderOptions($agentHook['event'], $agentHook['agent']));
    }

    private function buildRunRequest(): FlowsRunRequest
    {
        $timeBudget = $this->resolveTimeBudgetFlags();
        $memoryBudget = $this->resolveMemoryBudgetFlags();
        $cliBranch = $this->option('branch');
        /** @var string[] $argNames */
        $argNames = (array) $this->argument('names');

        return new FlowsRunRequest(
            $argNames,
            strval($this->option('config')),
            $this->option('fail-fast') ? true : null,
            $this->resolveProcessesFlag(),
            $this->csvOption('exclude-jobs'),
            $this->csvOption('only-jobs'),
            $this->resolveInputFilesFlags(true) ?? $this->hookInputFiles(),
            $this->resolveInvocationModeFromCli(),
            $timeBudget['warnAfter'],
            $timeBudget['failAfter'],
            $timeBudget['disabled'],
            $memoryBudget['warnAbove'],
            $memoryBudget['failAbove'],
            $memoryBudget['disabled'],
            $this->resolveAllocatorFlag(),
            $this->resolveStatsFlag(),
            is_string($cliBranch) && $cliBranch !== '' ? $cliBranch : null,
            (bool) $this->option('dry-run'),
            (bool) $this->option('monitor'),
            (bool) $this->option('save-history')
        );
    }

    /**
     * @return string[]
     */
    private function csvOption(string $name): array
    {
        $value = $this->option($name);
        if (empty($value)) {
            return [];
        }
        return array_map('trim', explode(',', strval($value)));
    }
}
