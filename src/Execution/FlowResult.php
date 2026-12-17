<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution;

use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\Memory\MemoryStats;

/**
 * @SuppressWarnings(PHPMD.TooManyFields) Aggregate of everything the reports read from a run.
 */
class FlowResult
{
    private string $flowName;

    /** @var JobResult[] */
    private array $jobResults;

    private string $totalTime;

    private int $peakEstimatedThreads;

    private int $threadBudget;

    private string $executionMode;

    private ?InputFilesResolution $inputFiles;

    /** @var string[]|null Normal flow names after meta-flow expansion (multi-flow runs only) */
    private ?array $expandedFlows;

    private ?EffectiveOptionsResolution $effectiveOptions;

    private ?TimeBudgetState $timeBudgetState;

    private ?MemoryBudgetState $memoryBudgetState = null;

    private ?MemoryStats $memoryStats = null;

    private ?ValidationResult $configValidation = null;

    private ?RuntimeBlock $runtime = null;

    /** FEAT-6: true when this result describes a `--dry-run` plan, not an executed run. */
    private bool $dryRun = false;

    private ?int $interruptSignal = null;

    /**
     * @param JobResult[] $jobResults
     * @param string[]|null $expandedFlows
     * @SuppressWarnings(PHPMD.ExcessiveParameterList) Immutable result aggregator.
     */
    public function __construct(
        string $flowName,
        array $jobResults,
        string $totalTime,
        int $peakEstimatedThreads = 0,
        int $threadBudget = 0,
        string $executionMode = 'full',
        ?InputFilesResolution $inputFiles = null,
        ?array $expandedFlows = null,
        ?EffectiveOptionsResolution $effectiveOptions = null,
        ?TimeBudgetState $timeBudgetState = null
    ) {
        $this->flowName = $flowName;
        $this->jobResults = $jobResults;
        $this->totalTime = $totalTime;
        $this->peakEstimatedThreads = $peakEstimatedThreads;
        $this->threadBudget = $threadBudget;
        $this->executionMode = $executionMode;
        $this->inputFiles = $inputFiles;
        $this->expandedFlows = $expandedFlows;
        $this->effectiveOptions = $effectiveOptions;
        $this->timeBudgetState = $timeBudgetState;
    }

    public function getFlowName(): string
    {
        return $this->flowName;
    }

    /** @return JobResult[] */
    public function getJobResults(): array
    {
        return $this->jobResults;
    }

    /**
     * Look up a job result by its declared name. Returns null when no job with
     * that name exists in the result set — callers that want to assert
     * presence should pair this with a null check (the test side typically
     * does `$this->assertNotNull(...)`).
     */
    public function getJobResult(string $name): ?JobResult
    {
        foreach ($this->jobResults as $result) {
            if ($result->getJobName() === $name) {
                return $result;
            }
        }
        return null;
    }

    public function isSuccess(): bool
    {
        if ($this->interruptSignal !== null) {
            return false;
        }

        foreach ($this->jobResults as $result) {
            if (!$result->isSuccess()) {
                return false;
            }
        }

        if ($this->memoryBudgetState !== null && $this->memoryBudgetState->isFailed()) {
            return false;
        }

        if ($this->timeBudgetState !== null && $this->timeBudgetState->isFailed()) {
            return false;
        }

        return true;
    }

    /** The signal that stopped the run from outside, or null when it ran to its end. */
    public function setInterruptSignal(?int $signal): void
    {
        $this->interruptSignal = $signal;
    }

    /**
     * Exit code of a run a signal stopped (128 + signal, what a shell reports
     * for a process that died of it), or null when none did. It applies to
     * every output format: nobody is left waiting for an answer.
     */
    public function getInterruptExitCode(): ?int
    {
        return $this->interruptSignal === null ? null : 128 + $this->interruptSignal;
    }

    public function getTotalTime(): string
    {
        return $this->totalTime;
    }

    public function getFailedCount(): int
    {
        return count(array_filter(
            $this->jobResults,
            fn(JobResult $result) => !$result->isSuccess() && !$result->isSkipped()
        ));
    }

    public function getPassedCount(): int
    {
        return count(array_filter(
            $this->jobResults,
            fn(JobResult $result) => $result->isSuccess() && !$result->isSkipped()
        ));
    }

    public function getPeakEstimatedThreads(): int
    {
        return $this->peakEstimatedThreads;
    }

    public function getThreadBudget(): int
    {
        return $this->threadBudget;
    }

    public function getExecutionMode(): string
    {
        return $this->executionMode;
    }

    /** FEAT-6: whether this result is a `--dry-run` plan (no processes executed). */
    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function markDryRun(): void
    {
        $this->dryRun = true;
    }

    public function getSkippedCount(): int
    {
        return count(array_filter($this->jobResults, fn(JobResult $result) => $result->isSkipped()));
    }

    public function getInputFiles(): ?InputFilesResolution
    {
        return $this->inputFiles;
    }

    /**
     * @return string[]|null Normal flow names after meta-flow expansion;
     *                      null for `flow X` and single-flow degenerate runs.
     */
    public function getExpandedFlows(): ?array
    {
        return $this->expandedFlows;
    }

    public function getEffectiveOptions(): ?EffectiveOptionsResolution
    {
        return $this->effectiveOptions;
    }

    public function getTimeBudgetState(): ?TimeBudgetState
    {
        return $this->timeBudgetState;
    }

    public function getMemoryBudgetState(): ?MemoryBudgetState
    {
        return $this->memoryBudgetState;
    }

    public function setMemoryBudgetState(?MemoryBudgetState $state): void
    {
        $this->memoryBudgetState = $state;
    }

    public function getMemoryStats(): ?MemoryStats
    {
        return $this->memoryStats;
    }

    public function setMemoryStats(?MemoryStats $stats): void
    {
        $this->memoryStats = $stats;
    }

    /**
     * Attach the runtime diagnostics + flow span (FEAT-14) so JsonResultFormatter
     * serialises the `runtime` node. Null until the runner sets it.
     */
    public function setRuntime(?RuntimeBlock $runtime): void
    {
        $this->runtime = $runtime;
    }

    public function getRuntime(): ?RuntimeBlock
    {
        return $this->runtime;
    }

    /**
     * Attach the parsing-time ValidationResult so structured output formatters
     * (JSON v2, SARIF) can serialize warnings and deprecations alongside the
     * execution data. Null until the command opts in by calling this setter.
     */
    public function setConfigValidation(ValidationResult $validation): void
    {
        $this->configValidation = $validation;
    }

    public function getConfigValidation(): ?ValidationResult
    {
        return $this->configValidation;
    }
}
