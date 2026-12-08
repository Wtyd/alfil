<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Execution\MemoryBudgetState;
use Wtyd\Alfil\Execution\TimeBudgetState;
use Wtyd\Alfil\Output\ClaudeCodeResultFormatter;

class ClaudeCodeResultFormatterTest extends UnitTestCase
{
    private function formatter(): ClaudeCodeResultFormatter
    {
        return new ClaudeCodeResultFormatter();
    }

    /** @test F1 all-pass: silent, empty stdout so the agent is not blocked. */
    function it_returns_empty_string_when_every_job_passes()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, 'no errors', '1s', false, null, 'phpstan', 0),
            new JobResult('phpcs_src', true, '', '1s', false, null, 'phpcs', 0),
        ], '2s');

        $this->assertSame('', $this->formatter()->format($result));
    }

    /** @test F2=1: a single failed job yields a block decision with its output. */
    function it_emits_block_decision_with_single_failed_job_output()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, 'src/User.php:14 method not found', '1s', false, null, 'phpstan', 1),
        ], '1s');

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame('block', $data['decision']);
        $this->assertSame("## phpstan_src\nsrc/User.php:14 method not found", $data['reason']);
    }

    /** @test F2>=2 / AC-003: the reason aggregates every failed job, in run order, `\n\n`-separated. */
    function it_aggregates_all_failed_jobs_into_the_reason_in_order()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, 'stan error', '1s', false, null, 'phpstan', 1),
            new JobResult('phpmd_src', false, 'md error', '1s', false, null, 'phpmd', 1),
        ], '2s');

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame("## phpstan_src\nstan error\n\n## phpmd_src\nmd error", $data['reason']);
    }

    /** @test Only failed jobs reach the reason; passing jobs are not listed. */
    function it_excludes_passing_jobs_from_the_reason()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, 'all good', '1s', false, null, 'phpstan', 0),
            new JobResult('phpmd_src', false, 'md error', '1s', false, null, 'phpmd', 1),
        ], '2s');

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame("## phpmd_src\nmd error", $data['reason']);
    }

    /** @test F4: skipped jobs are excluded from the reason even if flagged unsuccessful. */
    function it_excludes_skipped_jobs_from_the_reason()
    {
        $result = new FlowResult('qa', [
            // skipped=true (10th arg), skipReason set.
            new JobResult('phpunit', false, 'was skipped', '0s', false, null, 'phpunit', null, [], true, 'no files'),
            new JobResult('phpmd_src', false, 'md error', '1s', false, null, 'phpmd', 1),
        ], '1s');

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame("## phpmd_src\nmd error", $data['reason']);
    }

    /** @test F3 / AC-004: ANSI is stripped and quotes/newlines/tabs survive a JSON round-trip. */
    function it_strips_ansi_and_escapes_conflicting_characters()
    {
        $rawOutput = "\033[31mError\033[0m: \"quoted\"\n\twith tab";

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, $rawOutput, '1s', false, null, 'phpstan', 1),
        ], '1s');

        $json = $this->formatter()->format($result);

        // The payload is a single line of valid JSON (no raw control bytes).
        $this->assertStringNotContainsString("\033", $json);
        $data = json_decode($json, true);
        $this->assertNotNull($data, 'payload must be parseable JSON');
        $this->assertSame("## phpstan_src\nError: \"quoted\"\n\twith tab", $data['reason']);
    }

    /** @test Budget-fail with all jobs passing still blocks, with the budget reason. */
    function it_reports_the_budget_reason_when_the_flow_fails_on_time_budget_only()
    {
        $timeBudget = new TimeBudgetState(null, 30, 45.0, false, true);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, 'ok', '45s', false, null, 'phpstan', 0),
        ], '45s', 0, 0, 'full', null, null, null, $timeBudget);

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame('block', $data['decision']);
        $this->assertStringContainsString('time-budget exceeded', $data['reason']);
        $this->assertStringContainsString('limit 30s', $data['reason']);
    }

    /**
     * @test
     *
     * A present-but-not-failed time budget must NOT add a time reason, while a
     * failed memory budget must add its own. This pins both budget guards:
     * it kills the `time && → ||` mutant (which would wrongly add the time
     * reason) and the `memory && → && !` mutant (which would drop the memory
     * reason).
     */
    function it_only_reports_the_budget_that_actually_failed()
    {
        $timePresentNotFailed = new TimeBudgetState(null, 30, 20.0, false, false);
        $memoryFailed = new MemoryBudgetState(null, 100, 250, 5.0, [], false, true);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, 'ok', '5s', false, null, 'phpstan', 0),
        ], '5s', 0, 0, 'full', null, null, null, $timePresentNotFailed);
        $result->setMemoryBudgetState($memoryFailed);

        $data = json_decode($this->formatter()->format($result), true);

        $this->assertSame('block', $data['decision']);
        $this->assertStringContainsString('memory-budget exceeded', $data['reason']);
        $this->assertStringNotContainsString('time-budget exceeded', $data['reason']);
    }

    /** @test The payload is a single compact line (a stop hook reads stdout as one JSON value). */
    function it_emits_a_single_line_payload()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, "line one\nline two", '1s', false, null, 'phpstan', 1),
        ], '1s');

        $json = $this->formatter()->format($result);

        // No literal newline outside the JSON-escaped string.
        $this->assertStringNotContainsString("\n", $json);
    }

    // ---- a failed job always comes with a reason the agent can act on ----

    /**
     * A job's own output is not the only way it fails: its `fail-after` or its
     * memory `fail-above` flips a passing tool to KO, the scheduler kills it,
     * or it simply exits non-zero without a word. The section used to be the
     * bare heading, and the agent was blocked with nothing to act on.
     *
     * @test
     * @dataProvider failedJobSections
     */
    function it_explains_a_failed_job_whatever_made_it_fail(JobResult $job, string $expectedSection)
    {
        $data = json_decode($this->formatter()->format(new FlowResult('qa', [$job], '1s')), true);

        $this->assertSame($expectedSection, $data['reason']);
    }

    /** @return array<string, array{0: JobResult, 1: string}> */
    public function failedJobSections(): array
    {
        $time = 'Job time threshold exceeded: took 2.0s, fail-after 1s';
        $memory = 'Job memory threshold exceeded: peak 300 MB, fail-above 200 MB';

        return [
            'output, nothing else' => [
                $this->failedJob('boom', 1),
                "## lint\nboom",
            ],
            'no output, exit code known' => [
                $this->failedJob('', 1),
                "## lint\nNo output (exit code 1)",
            ],
            'blank output counts as none' => [
                $this->failedJob(" \n\t", 2),
                "## lint\nNo output (exit code 2)",
            ],
            'no output, exit code unknown' => [
                $this->failedJob('', null),
                "## lint\nNo output",
            ],
            'time threshold failed, tool passed in silence' => [
                $this->failedJob('', 0, JobResult::THRESHOLD_FAILED),
                "## lint\n$time",
            ],
            'time threshold failed, tool passed with output' => [
                $this->failedJob('all good', 0, JobResult::THRESHOLD_FAILED),
                "## lint\nall good\n$time",
            ],
            'time threshold failed on a tool that failed too' => [
                $this->failedJob('boom', 1, JobResult::THRESHOLD_FAILED),
                "## lint\nboom\n$time",
            ],
            'time threshold only warned: not a reason' => [
                $this->failedJob('', 1, JobResult::THRESHOLD_WARNED),
                "## lint\nNo output (exit code 1)",
            ],
            'memory threshold failed' => [
                $this->failedJob('', 0)->withMemoryPeak(300)
                    ->withMemoryThreshold(JobResult::MEMORY_THRESHOLD_FAILED, JobResult::MEMORY_REASON_FAIL, 100, 200),
                "## lint\n$memory",
            ],
            'memory threshold only warned: not a reason' => [
                $this->failedJob('', 1)->withMemoryPeak(150)
                    ->withMemoryThreshold(JobResult::MEMORY_THRESHOLD_WARNED, JobResult::MEMORY_REASON_WARN, 100, 200),
                "## lint\nNo output (exit code 1)",
            ],
            'both thresholds failed' => [
                $this->failedJob('', 0, JobResult::THRESHOLD_FAILED)->withMemoryPeak(300)
                    ->withMemoryThreshold(JobResult::MEMORY_THRESHOLD_FAILED, JobResult::MEMORY_REASON_FAIL, 100, 200),
                "## lint\n$time\n$memory",
            ],
            'killed by the scheduler' => [
                $this->failedJob('', null)->withKilled('flow memory-budget exceeded'),
                "## lint\nJob killed: flow memory-budget exceeded",
            ],
            'killed after printing something' => [
                $this->failedJob('half way', null)->withKilled('flow memory-budget exceeded'),
                "## lint\nhalf way\nJob killed: flow memory-budget exceeded",
            ],
        ];
    }

    private function failedJob(string $output, ?int $exitCode, int $thresholdState = JobResult::THRESHOLD_NONE): JobResult
    {
        return new JobResult(
            'lint',
            false,
            $output,
            '2s',
            false,
            null,
            'custom',
            $exitCode,
            [],
            false,
            null,
            null,
            null,
            2.04,
            $thresholdState,
            $thresholdState === JobResult::THRESHOLD_NONE ? null : JobResult::THRESHOLD_REASON_FAIL,
            1,
            1
        );
    }

    // ---- hook event: the shape of the payload ----

    private const BLOCK = '{"decision":"block","reason":%s}';
    private const DENY = '{"hookSpecificOutput":{"hookEventName":"PreToolUse",'
        . '"permissionDecision":"deny","permissionDecisionReason":%s}}';

    /**
     * @test The event decides the envelope and nothing else: the reason is the
     *       same text under every event, and so is the silence of a passing run.
     * @dataProvider payloadShapes
     */
    function it_wraps_the_reason_in_the_shape_of_the_hook_event(
        ?string $hookEvent,
        string $outcome,
        string $expected
    ) {
        $formatter = $hookEvent === null
            ? new ClaudeCodeResultFormatter()
            : new ClaudeCodeResultFormatter($hookEvent);

        $this->assertSame($expected, $formatter->format($this->resultFor($outcome)));
    }

    /** @return array<string, array{0: ?string, 1: string, 2: string}> */
    public function payloadShapes(): array
    {
        $reasons = [
            'job fails'        => '"## phpstan_src\\nboom"',
            'budget only'      => '"Flow time-budget exceeded: total job time 45.0s, limit 30s"',
            // json_encode refuses invalid UTF-8: the stand-in has to keep the shape too.
            'cannot be encoded' => '"alfil: JSON encoding failed"',
        ];
        $envelopes = [
            'no event'      => [null, self::BLOCK],
            'stop'          => ['stop', self::BLOCK],
            'post-tool-use' => ['post-tool-use', self::BLOCK],
            'pre-tool-use'  => ['pre-tool-use', self::DENY],
        ];

        $cases = [];
        foreach ($envelopes as $eventLabel => [$hookEvent, $envelope]) {
            $cases["$eventLabel · passes"] = [$hookEvent, 'passes', ''];
            foreach ($reasons as $outcome => $reason) {
                $cases["$eventLabel · $outcome"] = [$hookEvent, $outcome, sprintf($envelope, $reason)];
            }
        }

        return $cases;
    }

    private function resultFor(string $outcome): FlowResult
    {
        switch ($outcome) {
            case 'passes':
                return new FlowResult('qa', [
                    new JobResult('phpstan_src', true, 'ok', '1s', false, null, 'phpstan', 0),
                ], '1s');
            case 'budget only':
                return new FlowResult('qa', [
                    new JobResult('phpstan_src', true, 'ok', '45s', false, null, 'phpstan', 0),
                ], '45s', 0, 0, 'full', null, null, null, new TimeBudgetState(null, 30, 45.0, false, true));
            case 'cannot be encoded':
                return new FlowResult('qa', [
                    new JobResult('phpstan_src', false, "bad byte \xB1 here", '1s', false, null, 'phpstan', 1),
                ], '1s');
            default:
                return new FlowResult('qa', [
                    new JobResult('phpstan_src', false, 'boom', '1s', false, null, 'phpstan', 1),
                ], '1s');
        }
    }
}
