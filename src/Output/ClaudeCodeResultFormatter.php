<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Execution\MemoryBudgetState;
use Wtyd\Alfil\Execution\TimeBudgetState;
use Wtyd\Alfil\Output\Concerns\StripsAnsi;

/**
 * Renders a {@see FlowResult} as the Claude Code stop-hook protocol (FEAT-15).
 *
 * Contract:
 *  - Success → empty string. The hook stays silent and the agent is not blocked.
 *  - Failure → `{"decision":"block","reason":"## job\n<output>\n\n## job2\n…"}`.
 *
 * The `reason` aggregates the plain-text output of every failed (non-skipped)
 * job under a Markdown `## <jobName>` heading. ANSI escapes are stripped and
 * `json_encode` escapes quotes/newlines/tabs, so the payload is always a single
 * parseable JSON line. A job that did not fail by what it printed — a per-job
 * threshold, a kill, a silent non-zero exit — says so in its section. When the
 * flow fails purely on a time/memory budget (every job passed), the reason
 * carries the budget explanation instead.
 *
 * The hook event (`--hook-event`) changes the envelope, never the reason: Stop
 * and PostToolUse take the block decision above, PreToolUse takes
 * `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny",
 * "permissionDecisionReason":"…"}}`.
 *
 * @see OutputFormats::exitCodeFor() for why this format always exits 0.
 */
class ClaudeCodeResultFormatter implements ResultFormatter
{
    use StripsAnsi;

    private string $hookEvent;

    public function __construct(string $hookEvent = RenderOptions::HOOK_EVENT_STOP)
    {
        $this->hookEvent = $hookEvent;
    }

    public function format(FlowResult $result): string
    {
        if ($result->isSuccess()) {
            return '';
        }

        $sections = $this->failedJobSections($result);

        if ($sections === []) {
            // All jobs passed but the flow still failed → a budget overrun.
            $budget = $this->budgetReason($result);
            if ($budget !== '') {
                $sections[] = $budget;
            }
        }

        $json = json_encode(
            $this->payload(implode("\n\n", $sections)),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        // json_encode refuses invalid UTF-8, which a tool's output can carry.
        // The stand-in keeps the event's shape: the agent must still be stopped.
        return $json !== false
            ? $json
            : (string) json_encode($this->payload('alfil: JSON encoding failed'));
    }

    /**
     * The envelope the agent expects for the hook event.
     *
     * @return array<string, mixed>
     */
    private function payload(string $reason): array
    {
        if ($this->hookEvent === RenderOptions::HOOK_EVENT_PRE_TOOL_USE) {
            return [
                'hookSpecificOutput' => [
                    'hookEventName'            => 'PreToolUse',
                    'permissionDecision'       => 'deny',
                    'permissionDecisionReason' => $reason,
                ],
            ];
        }

        return ['decision' => 'block', 'reason' => $reason];
    }

    /**
     * One `## <jobName>\n<output>` section per failed, non-skipped job, in run order.
     *
     * @return string[]
     */
    private function failedJobSections(FlowResult $result): array
    {
        $sections = [];
        foreach ($result->getJobResults() as $job) {
            if ($job->isSuccess() || $job->isSkipped()) {
                continue;
            }
            $sections[] = $this->section($job);
        }

        return $sections;
    }

    private function section(JobResult $job): string
    {
        $lines = $this->failureCauses($job);

        $output = trim($this->stripAnsi($job->getOutput()));
        if ($output !== '') {
            array_unshift($lines, $output);
        }

        if ($lines === []) {
            $exitCode = $job->getExitCode();
            $lines[] = $exitCode === null ? 'No output' : "No output (exit code $exitCode)";
        }

        return "## {$job->getJobName()}\n" . implode("\n", $lines);
    }

    /**
     * What failed the job besides its own output: a per-job threshold that
     * flipped a passing tool to KO, or the scheduler killing it. Without these
     * the section of such a job is a bare heading and the agent is blocked
     * with nothing to act on.
     *
     * @return string[]
     */
    private function failureCauses(JobResult $job): array
    {
        $causes = [];

        if ($job->isThresholdFailed()) {
            $took = number_format($job->getDurationSeconds(), 1);
            $causes[] = "Job time threshold exceeded: took {$took}s, fail-after {$job->getConfiguredFailAfter()}s";
        }

        if ($job->isMemoryFailed()) {
            $causes[] = "Job memory threshold exceeded: peak {$job->getMemoryPeak()} MB, "
                . "fail-above {$job->getConfiguredMemoryFail()} MB";
        }

        if ($job->getKilledReason() !== null) {
            $causes[] = "Job killed: {$job->getKilledReason()}";
        }

        return $causes;
    }

    /**
     * Human-readable reason for a flow that failed solely on a budget (no job KO).
     */
    private function budgetReason(FlowResult $result): string
    {
        $reasons = [];

        $time = $result->getTimeBudgetState();
        if ($time !== null && $time->isFailed()) {
            $reasons[] = $this->timeBudgetReason($time);
        }

        $memory = $result->getMemoryBudgetState();
        if ($memory !== null && $memory->isFailed()) {
            $reasons[] = $this->memoryBudgetReason($memory);
        }

        return implode("\n", $reasons);
    }

    private function timeBudgetReason(TimeBudgetState $state): string
    {
        $total = number_format($state->getTotalJobDuration(), 1);

        return "Flow time-budget exceeded: total job time {$total}s, limit {$state->getFailAfter()}s";
    }

    private function memoryBudgetReason(MemoryBudgetState $state): string
    {
        return "Flow memory-budget exceeded: peak {$state->getPeakObserved()} MB, limit {$state->getFailAbove()} MB";
    }
}
