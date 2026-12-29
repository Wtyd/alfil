<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\FakeProcessPool;
use Tests\Doubles\InjectableFlowExecutor;
use Tests\Doubles\OutputHandlerSpy;
use Wtyd\Alfil\Configuration\FlowDependencyGraph;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\JobRef;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * Verifies the fail-fast contract of FlowExecutor across the two paths
 * (parallel pool / sequential loop). All parallel tests use FakeProcessPool
 * so no real subprocess is spawned — the executor walks its inner loop
 * deterministically and the fake pool enforces a safety cap that would
 * trip if a regression turned the loop into a livelock.
 *
 * After FEAT-3 the fail-fast contract is: jobs in `running` finish
 * naturally (no terminateAll), the queue is drained with `skipped by
 * fail-fast` (or the FEAT-3 needs-aware reason when a dependency graph
 * is in play), and every queued job emits an `onJobSkipped` event so
 * structured formats still report the full plan.
 */
class FlowExecutorFailFastTest extends UnitTestCase
{
    /**
     * @test
     * When fail-fast triggers in parallel mode, jobs that were running at
     * the failure point still appear in the results with their output
     * collected. They finish naturally — fail-fast no longer terminates
     * them.
     */
    public function parallel_fail_fast_collects_results_from_in_flight_jobs(): void
    {
        $fastFail = new CustomJob(new JobConfiguration('fast_fail', 'custom', [
            'script' => 'unused-by-fake',
        ]));
        $slowJob = new CustomJob(new JobConfiguration('slow_job', 'custom', [
            'script' => 'unused-by-fake',
        ]));

        $pool = new FakeProcessPool(2);
        $pool->programResult('fast_fail', 1, 'fast output');
        $pool->programResult('slow_job', 0, 'slow partial output', '', 2);

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$fastFail, $slowJob], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $this->assertNotNull($result->getJobResult('fast_fail'));
        $this->assertNotNull($result->getJobResult('slow_job'));
        $this->assertCount(2, $result->getJobResults());
    }

    /**
     * @test
     * The output of an in-flight job at the failure point is captured. The
     * fake pool keeps slow_job in the running set for two polls so the
     * executor goes through one fail-fast iteration before it finishes
     * naturally.
     */
    public function parallel_fail_fast_captures_output_from_in_flight_jobs(): void
    {
        $fastFail = new CustomJob(new JobConfiguration('fast_fail', 'custom', [
            'script' => 'unused-by-fake',
        ]));
        $slowJob = new CustomJob(new JobConfiguration('slow_job', 'custom', [
            'script' => 'unused-by-fake',
        ]));

        $pool = new FakeProcessPool(2);
        $pool->programResult('fast_fail', 1, 'fail output');
        $pool->programResult('slow_job', 0, 'partial data', '', 3);

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$fastFail, $slowJob], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $slowResult = $result->getJobResult('slow_job');
        $this->assertNotNull($slowResult, 'slow_job should be in results');
        $this->assertStringContainsString('partial data', $slowResult->getOutput());
    }

    /**
     * @test
     * With 3 jobs (processes=2, fail-fast): fast_fail starts and exits 1
     * immediately, slow_job is in-flight, queued_job never starts. All
     * three appear in results: fast_fail failed, slow_job completes
     * naturally with the programmed exit code, queued_job is skipped with
     * `skipped by fail-fast`.
     */
    public function parallel_fail_fast_with_queued_and_in_flight_jobs(): void
    {
        $fastFail = new CustomJob(new JobConfiguration('fast_fail', 'custom', ['script' => 'unused-by-fake']));
        $slowJob = new CustomJob(new JobConfiguration('slow_job', 'custom', ['script' => 'unused-by-fake']));
        $queuedJob = new CustomJob(new JobConfiguration('queued_job', 'custom', ['script' => 'unused-by-fake']));

        $pool = new FakeProcessPool(2);
        $pool->programResult('fast_fail', 1, 'fail');
        $pool->programResult('slow_job', 0, 'slow', '', 2);
        // queued_job is never started, so its programmed result is irrelevant —
        // fail-fast drains it as skipped before its slot is ever filled.

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$fastFail, $slowJob, $queuedJob], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $this->assertNotNull($result->getJobResult('fast_fail'));
        $this->assertNotNull($result->getJobResult('slow_job'));
        $queuedResult = $result->getJobResult('queued_job');
        $this->assertNotNull($queuedResult);
        $this->assertCount(3, $result->getJobResults());

        $this->assertTrue($queuedResult->isSkipped());
        $this->assertSame('skipped by fail-fast', $queuedResult->getSkipReason());
    }

    /**
     * @test
     * Sequential mode (processes=1) is independent of ProcessPool — it runs
     * jobs one by one and never reaches `executeParallel`. The shell calls
     * here are immediate (`exit 1`, `echo`) so the test is fast without
     * needing a fake.
     */
    public function sequential_fail_fast_includes_remaining_jobs_as_skipped_in_results(): void
    {
        $executor = new FlowExecutor(new NullOutputHandler());

        $jobs = [
            new CustomJob(new JobConfiguration('fail', 'custom', ['script' => 'exit 1'])),
            new CustomJob(new JobConfiguration('never', 'custom', ['script' => 'echo never'])),
            new CustomJob(new JobConfiguration('also_never', 'custom', ['script' => 'echo also'])),
        ];

        $plan = new FlowPlan('test', $jobs, new OptionsConfiguration(true, 1));
        $result = $executor->execute($plan);

        $jobNames = array_map(fn($r) => $r->getJobName(), $result->getJobResults());
        $this->assertSame(['fail', 'never', 'also_never'], $jobNames);

        $skippedResults = array_filter($result->getJobResults(), fn($r) => $r->isSkipped());
        $this->assertCount(2, $skippedResults);
        foreach ($skippedResults as $jr) {
            $this->assertSame('skipped by fail-fast', $jr->getSkipReason());
        }
    }

    /** @test */
    public function sequential_fail_fast_preserves_type_and_paths_in_skipped_results(): void
    {
        $executor = new FlowExecutor(new NullOutputHandler());

        $jobs = [
            new CustomJob(new JobConfiguration('fail', 'custom', ['script' => 'exit 1', 'paths' => ['src']])),
            new CustomJob(new JobConfiguration('never', 'custom', ['script' => 'echo never', 'paths' => ['tests']])),
        ];

        $plan = new FlowPlan('test', $jobs, new OptionsConfiguration(true, 1));
        $result = $executor->execute($plan);

        $neverResult = $result->getJobResult('never');
        $this->assertNotNull($neverResult);
        $this->assertSame('custom', $neverResult->getType());
        $this->assertSame(['tests'], $neverResult->getPaths());
    }

    /**
     * @test
     * Two jobs that finish within the SAME `pollCompleted()` batch (both
     * `releaseAfterPolls = 0`): the first in iteration order fails under
     * fail-fast. The second already completed — its result must still reach
     * `$results`. Regression guard for the same-batch loss: the fail-fast
     * `break` exits the `foreach (pollCompleted() as ...)` loop, but
     * `pollCompleted()` already removed the second entry from `running`, so a
     * naive `break` drops its JobResult entirely (missing from JSON/report).
     */
    public function parallel_fail_fast_keeps_results_of_jobs_completing_in_the_same_poll(): void
    {
        $fastFail = new CustomJob(new JobConfiguration('fast_fail', 'custom', ['script' => 'unused-by-fake']));
        $sameBatchPass = new CustomJob(new JobConfiguration('same_batch_pass', 'custom', ['script' => 'unused-by-fake']));

        // Both release on the first poll → pollCompleted() returns them together.
        $pool = new FakeProcessPool(2);
        $pool->programResult('fast_fail', 1, 'fail output');
        $pool->programResult('same_batch_pass', 0, 'passing output');

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$fastFail, $sameBatchPass], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $sameBatchResult = $result->getJobResult('same_batch_pass');
        $this->assertNotNull($sameBatchResult, 'same_batch_pass completed in the failing batch but its result was dropped');
        $this->assertTrue($sameBatchResult->isSuccess());
        $this->assertCount(2, $result->getJobResults());
    }

    /**
     * @test
     * Two jobs that BOTH fail in the same `pollCompleted()` batch under
     * fail-fast. Exercises the one-shot drain guard (`!$failFastTriggered`):
     * the drain runs once, both failures are collected, and the third
     * (queued) job is skipped exactly once — not drained twice.
     */
    public function parallel_fail_fast_two_failures_in_same_poll_drain_queue_once(): void
    {
        $failA = new CustomJob(new JobConfiguration('fail_a', 'custom', ['script' => 'unused-by-fake']));
        $failB = new CustomJob(new JobConfiguration('fail_b', 'custom', ['script' => 'unused-by-fake']));
        $queued = new CustomJob(new JobConfiguration('queued', 'custom', ['script' => 'unused-by-fake']));

        // Both failing jobs release on the first poll → same batch. processes=2
        // keeps `queued` in the queue until fail-fast drains it.
        $pool = new FakeProcessPool(2);
        $pool->programResult('fail_a', 1, 'a output');
        $pool->programResult('fail_b', 1, 'b output');

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$failA, $failB, $queued], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $this->assertFalse($result->getJobResult('fail_a')->isSuccess());
        $this->assertFalse($result->getJobResult('fail_b')->isSuccess());
        $queuedResult = $result->getJobResult('queued');
        $this->assertTrue($queuedResult->isSkipped());
        // Drained once → exactly three results, no duplicate skip for `queued`.
        $this->assertCount(3, $result->getJobResults());
    }

    /**
     * @test
     * Parallel-mode queued job preserves its type/paths in the skipped
     * JobResult so structured formatters (JSON, JUnit, SARIF, CodeClimate)
     * can emit the full plan, not just the subset that actually ran.
     */
    public function parallel_fail_fast_queued_job_preserves_type_and_paths(): void
    {
        $fastFail = new CustomJob(new JobConfiguration('fast_fail', 'custom', ['script' => 'unused-by-fake']));
        $slowJob = new CustomJob(new JobConfiguration('slow_job', 'custom', ['script' => 'unused-by-fake']));
        $queuedJob = new CustomJob(new JobConfiguration('queued_job', 'custom', [
            'script' => 'unused-by-fake',
            'paths'  => ['src/queued'],
        ]));

        $pool = new FakeProcessPool(2);
        $pool->programResult('fast_fail', 1, '');
        $pool->programResult('slow_job', 0, '', '', 2);

        $executor = new InjectableFlowExecutor(new NullOutputHandler());
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$fastFail, $slowJob, $queuedJob], new OptionsConfiguration(true, 2));
        $result = $executor->execute($plan);

        $queuedResult = $result->getJobResult('queued_job');
        $this->assertNotNull($queuedResult);
        $this->assertTrue($queuedResult->isSkipped());
        $this->assertSame('custom', $queuedResult->getType());
        $this->assertSame(['src/queued'], $queuedResult->getPaths());
    }

    /**
     * Decision table of the fail-fast trigger (FlowExecutor:825, factors.md
     * §fail-fast). INVARIANT: the queue is drained as skipped ONLY when
     * fail-fast is on AND a job failed. The two pathogenic rows (on+pass,
     * off+fail) kill the LogicalAnd mutant (`&&→||`) that would drain the
     * queue on any first result. Pool of 1 slot keeps the second job queued
     * while the first resolves.
     *
     * @test
     * @dataProvider failFastTriggerCases
     * @param array<int, array{job: string, reason: string}> $expectedSkips
     */
    public function queue_is_drained_only_when_fail_fast_is_on_and_a_job_failed(
        bool $failFast,
        int $firstExitCode,
        array $expectedSkips,
        bool $secondMustRun
    ): void {
        $first = new CustomJob(new JobConfiguration('first', 'custom', ['script' => 'unused-by-fake']));
        $second = new CustomJob(new JobConfiguration('second', 'custom', ['script' => 'unused-by-fake']));

        $pool = new FakeProcessPool(1);
        $pool->programResult('first', $firstExitCode, 'first output');
        $pool->programResult('second', 0, 'second output');

        $spy = new OutputHandlerSpy();
        $executor = new InjectableFlowExecutor($spy);
        $executor->injectPool($pool);

        $plan = new FlowPlan('test', [$first, $second], new OptionsConfiguration($failFast, 2));
        $result = $executor->execute($plan);

        $this->assertSame($expectedSkips, $spy->skippedJobs);
        $this->assertCount(2, $result->getJobResults(), 'every planned job must appear in the results');

        $secondResult = $result->getJobResult('second');
        $this->assertNotNull($secondResult);
        if ($secondMustRun) {
            $this->assertFalse($secondResult->isSkipped(), 'the queued job must run, not be drained');
            $this->assertTrue($secondResult->isSuccess());
        } else {
            $this->assertTrue($secondResult->isSkipped());
        }
    }

    /** @return array<string, array{0: bool, 1: int, 2: array<int, array{job: string, reason: string}>, 3: bool}> */
    public function failFastTriggerCases(): array
    {
        return [
            // failFast, firstExitCode, expectedSkips, secondMustRun
            'on + failure → queue drained (covered row)' => [
                true,
                1,
                [['job' => 'second', 'reason' => 'skipped by fail-fast']],
                false,
            ],
            'on + success → nothing skipped (pathogenic)' => [true, 0, [], true],
            'off + failure → nothing skipped (pathogenic)' => [false, 1, [], true],
            'off + success → nothing skipped' => [false, 0, [], true],
        ];
    }

    /**
     * `ignore-errors-on-exit` turns a KO into an OK and `fail-after` an OK into a
     * KO: the queue and the jobs that need the first one have to follow that
     * verdict, whatever its exit code, and the exit code has to stay as it was.
     *
     * @test
     * @dataProvider verdictsOnTheFirstJob
     * @param array<string, mixed> $keys
     */
    public function the_rest_of_the_run_follows_the_verdict_on_a_job_and_not_its_exit_code(
        int $exitCode,
        array $keys,
        bool $failFast,
        bool $success,
        ?string $dependentSkip,
        ?string $independentSkip
    ): void {
        $graph = FlowDependencyGraph::build('test', [
            new JobRef('first'),
            new JobRef('dependent', null, null, ['first']),
            new JobRef('independent'),
        ], new ValidationResult());

        foreach (['sequential' => 1, 'parallel' => 2] as $path => $processes) {
            $pool = new FakeProcessPool(1);
            $pool->programResult('first', $exitCode);
            $executor = $this->executorWithAFastClock();
            $executor->injectPool($pool);

            $jobs = [
                new CustomJob(new JobConfiguration('first', 'custom', ['script' => "exit $exitCode"] + $keys)),
                new CustomJob(new JobConfiguration('dependent', 'custom', ['script' => 'exit 0'])),
                new CustomJob(new JobConfiguration('independent', 'custom', ['script' => 'exit 0'])),
            ];
            $options = new OptionsConfiguration($failFast, $processes);
            $result = $executor->execute(new FlowPlan('test', $jobs, $options, null, [], 'full', null, null, null, $graph));

            $first = $result->getJobResult('first');
            $this->assertSame([$success, $exitCode], [$first->isSuccess(), $first->getExitCode()], $path);
            $this->assertSame($dependentSkip, $result->getJobResult('dependent')->getSkipReason(), $path);
            $this->assertSame($independentSkip, $result->getJobResult('independent')->getSkipReason(), $path);
            $this->assertSame($success, $result->isSuccess(), $path);
        }
    }

    /** @return array<string, array{0: int, 1: array<string, mixed>, 2: bool, 3: bool, 4: ?string, 5: ?string}> factors.md §11 */
    public function verdictsOnTheFirstJob(): array
    {
        $ignored = ['ignore-errors-on-exit' => true];
        $late = ['fail-after' => 1];
        $needs = 'needs first failed';
        $failFast = 'skipped by fail-fast';

        return [
            // exitCode, keys, failFast, success, skip reason of the dependent and of the independent job
            'exit 0 · fail-fast'                  => [0, [], true, true, null, null],
            'exit 1 · fail-fast'                  => [1, [], true, false, $needs, $failFast],
            'exit 1 · no fail-fast'               => [1, [], false, false, $needs, null],
            'exit 1 ignored · fail-fast'          => [1, $ignored, true, true, null, null],
            'exit 0 but late · fail-fast'         => [0, $late, true, false, $needs, $failFast],
            'exit 0 but late · no fail-fast'      => [0, $late, false, false, $needs, null],
            'exit 1 ignored but late · fail-fast' => [1, $ignored + $late, true, false, $needs, $failFast],
        ];
    }

    /** Its clock moves 10 s each time it is read: every job takes longer than a `fail-after` of 1. */
    private function executorWithAFastClock(): InjectableFlowExecutor
    {
        return new class (new NullOutputHandler()) extends InjectableFlowExecutor {
            public function __construct(NullOutputHandler $output)
            {
                parent::__construct($output);
                $now = microtime(true);
                $this->setClock(static function () use (&$now): float {
                    return $now += 10;
                });
            }
        };
    }
}
