<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Doubles\ClockedFlowExecutor;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\FlowDependencyGraph;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\JobRef;
use Wtyd\Alfil\Configuration\MemoryBudgetConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;
use Wtyd\Alfil\Output\OutputHandler;

/**
 * The per-job `timeout` in both execution loops, against real processes. Only
 * the clock is false: it moves a little each time it is read, so a job runs past
 * a second in some twenty polls.
 *
 * @see factors-timeout.md
 */
class FlowExecutorTimeoutTest extends UnitTestCase
{
    private const REASON = 'timeout of 1s exceeded';

    /** Seconds the clock is ahead of the real one. */
    private float $ahead = 0.0;

    /** Seconds it moves each time it is read; 0 leaves the real pace. */
    private float $perReading = 0.04;

    private OutputHandler $outputHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outputHandler = new NullOutputHandler();
    }

    public function paths(): array
    {
        return ['sequential' => [1], 'parallel' => [2]];
    }

    /**
     * @test
     * @dataProvider paths
     * Not on Windows: its scripts chain commands with `;`, which cmd.exe does not read.
     * @requires OS Linux|Darwin
     */
    public function a_job_is_killed_when_it_runs_past_its_timeout(int $processes): void
    {
        $start = microtime(true);
        $result = $this->runJobs($processes, [
            $this->job('stuck', 'echo half; sleep 20', ['timeout' => 1]),
            $this->job('next', 'sleep 0.1'),
        ]);

        $this->assertLessThan(6, microtime(true) - $start);
        $this->assertFalse($result->isSuccess());
        $this->assertKilled($result->getJobResult('stuck'));
        $this->assertStringContainsString('half', $result->getJobResult('stuck')->getOutput());
        $this->assertTrue($result->getJobResult('next')->isSuccess());
    }

    /**
     * @test
     * @dataProvider paths
     */
    public function a_job_that_ends_in_time_keeps_its_own_result(int $processes): void
    {
        $this->perReading = 0.0;
        $result = $this->runJobs($processes, [
            $this->job('passes', 'exit 0', ['timeout' => 5]),
            $this->job('fails', 'exit 3', ['timeout' => 5]),
        ]);

        $this->assertTrue($result->getJobResult('passes')->isSuccess());
        $this->assertSame(3, $result->getJobResult('fails')->getExitCode());
        $this->assertNull($result->getJobResult('passes')->getKilledReason());
        $this->assertNull($result->getJobResult('fails')->getKilledReason());
    }

    /** @test */
    public function the_time_waiting_for_its_turn_does_not_count(): void
    {
        $this->perReading = 0.0;
        $this->outputHandler = $this->twoSecondsGoByWhenItStarts('blocker');
        $result = $this->runJobs(1, [
            $this->job('blocker', 'true'),
            $this->job('next', 'true', ['timeout' => 1]),
        ]);

        $this->assertRanInTimeAfter('blocker', $result, ['next']);
    }

    /**
     * Greedy, so that each one waits for its own reason and not for the job
     * ahead of it in the queue. On the real clock, which is the one the pool
     * stamps the start of each job with: the blocker has to last longer than the
     * shortest `timeout` there is.
     *
     * @test
     * @group slow
     */
    public function the_time_waiting_for_cores_a_need_or_memory_does_not_count(): void
    {
        $this->perReading = 0.0;
        $refs = [new JobRef('blocker'), new JobRef('cores'), new JobRef('need', null, null, ['blocker']), new JobRef('memory')];
        $graph = FlowDependencyGraph::build('qa', $refs, new ValidationResult());
        $memory = new MemoryBudgetConfiguration(100, null);

        $result = $this->runPlan(new OptionsConfiguration(false, 4, null, 'full', '', [], null, $memory, 'greedy'), [
            $this->job('blocker', 'sleep 1.1', ['cores' => 3, 'memory' => 100]),
            $this->job('cores', 'sleep 0.1', ['timeout' => 1, 'cores' => 2]),
            $this->job('need', 'sleep 0.1', ['timeout' => 1]),
            $this->job('memory', 'sleep 0.1', ['timeout' => 1, 'memory' => 100]),
        ], $graph);

        $this->assertRanInTimeAfter('blocker', $result, ['cores', 'need', 'memory']);
    }

    /**
     * @test
     * @dataProvider paths
     */
    public function ignoring_the_errors_of_a_job_does_not_ignore_its_timeout(int $processes): void
    {
        $result = $this->runJobs($processes, [
            $this->job('stuck', 'sleep 20', ['timeout' => 1, 'ignore-errors-on-exit' => true]),
            $this->job('next', 'true'),
        ]);

        $this->assertKilled($result->getJobResult('stuck'));
    }

    /**
     * @test
     * Not on Windows: its scripts chain commands with `;`, which cmd.exe does not read.
     * @requires OS Linux|Darwin
     */
    public function the_jobs_running_next_to_it_end_by_themselves(): void
    {
        $bothKilled = sys_get_temp_dir() . '/alfil-both-killed-' . bin2hex(random_bytes(6));
        $this->outputHandler = $this->writesWhenTwoJobsHaveFailed($bothKilled);
        try {
            $result = $this->runJobs(3, [
                $this->job('stuck', 'sleep 20', ['timeout' => 1]),
                $this->job('also_stuck', 'sleep 20', ['timeout' => 1]),
                $this->job('slow', "for i in $(seq 500); do [ -e $bothKilled ] && echo done && break; sleep 0.01; done"),
            ]);
        } finally {
            @unlink($bothKilled);
        }

        $this->assertKilled($result->getJobResult('stuck'));
        $this->assertKilled($result->getJobResult('also_stuck'));
        $this->assertTrue($result->getJobResult('slow')->isSuccess());
        $this->assertStringContainsString('done', $result->getJobResult('slow')->getOutput());
    }

    /**
     * The cores and the memory of the killed job have to come back: `waiting`
     * needs all of them, and would never be admitted otherwise.
     *
     * @test
     */
    public function what_it_had_reserved_is_released(): void
    {
        $result = $this->runJobs(2, [
            $this->job('stuck', 'sleep 20', ['timeout' => 1, 'cores' => 2]),
            $this->job('waiting', 'echo in', ['cores' => 2]),
        ]);

        $this->assertKilled($result->getJobResult('stuck'));
        $this->assertTrue($result->getJobResult('waiting')->isSuccess());
    }

    /**
     * @test
     * @dataProvider paths
     */
    public function the_jobs_that_need_it_are_skipped(int $processes): void
    {
        $refs = [new JobRef('stuck'), new JobRef('dependent', null, null, ['stuck'])];
        $result = $this->runJobs($processes, [
            $this->job('stuck', 'sleep 20', ['timeout' => 1]),
            $this->job('dependent', 'true'),
        ], false, FlowDependencyGraph::build('qa', $refs, new ValidationResult()));

        $this->assertKilled($result->getJobResult('stuck'));
        $this->assertSame('needs stuck failed', $result->getJobResult('dependent')->getSkipReason());
    }

    /**
     * @test
     * @dataProvider paths
     */
    public function it_triggers_fail_fast_like_any_other_failure(int $processes): void
    {
        $result = $this->runJobs($processes, [
            $this->job('stuck', 'sleep 20', ['timeout' => 1, 'cores' => $processes]),
            $this->job('queued', 'true', ['cores' => $processes]),
        ], true);

        $this->assertKilled($result->getJobResult('stuck'));
        $this->assertSame('skipped by fail-fast', $result->getJobResult('queued')->getSkipReason());
    }

    /**
     * @test
     * @dataProvider paths
     * Not on Windows: its scripts chain commands with `;`, which cmd.exe does not read.
     * @requires OS Linux|Darwin
     */
    public function fail_after_still_waits_for_the_job_to_end(int $processes): void
    {
        $this->perReading = 2.0;
        $result = $this->runJobs($processes, [
            $this->job('slow', 'sleep 0.1; echo done', ['fail-after' => 1]),
            $this->job('next', 'true'),
        ]);

        $slow = $result->getJobResult('slow');
        $this->assertFalse($slow->isSuccess());
        $this->assertNull($slow->getKilledReason());
        $this->assertSame(0, $slow->getExitCode());
        $this->assertStringContainsString('done', $slow->getOutput());
    }

    private function assertKilled(?JobResult $result): void
    {
        $this->assertNotNull($result);
        $this->assertFalse($result->isSuccess());
        $this->assertSame(self::REASON, $result->getKilledReason());
    }

    /** @param string[] $names jobs that had to wait for the first one, longer than their own timeout */
    private function assertRanInTimeAfter(string $first, FlowResult $result, array $names): void
    {
        $this->assertGreaterThan(1.0, $result->getJobResult($first)->getDurationSeconds());
        foreach ($names as $name) {
            $job = $result->getJobResult($name);
            $this->assertGreaterThanOrEqual($result->getJobResult($first)->getEndedAt(), $job->getStartedAt(), $name);
            $this->assertNull($job->getKilledReason(), $name);
            $this->assertTrue($job->isSuccess(), $name);
        }
    }

    private function job(string $name, string $script, array $extra = []): CustomJob
    {
        return new CustomJob(new JobConfiguration($name, 'custom', ['script' => $script] + $extra));
    }

    /** @param CustomJob[] $jobs */
    private function runJobs(
        int $processes,
        array $jobs,
        bool $failFast = false,
        ?FlowDependencyGraph $graph = null
    ): FlowResult {
        return $this->runPlan(new OptionsConfiguration($failFast, $processes), $jobs, $graph);
    }

    /** @param CustomJob[] $jobs */
    private function runPlan(OptionsConfiguration $options, array $jobs, ?FlowDependencyGraph $graph): FlowResult
    {
        $plan = new FlowPlan('qa', $jobs, $options, null, [], 'full', null, null, null, $graph);
        $ahead = function (): float {
            return $this->ahead += $this->perReading;
        };

        return (new ClockedFlowExecutor($ahead, $this->outputHandler))->execute($plan);
    }

    private function writesWhenTwoJobsHaveFailed(string $path): OutputHandler
    {
        return new class ($path) extends NullOutputHandler {
            private string $path;

            private int $failed = 0;

            public function __construct(string $path)
            {
                $this->path = $path;
            }

            public function onJobError(string $jobName, string $time, string $output): void
            {
                if (++$this->failed === 2) {
                    touch($this->path);
                }
            }
        };
    }

    private function twoSecondsGoByWhenItStarts(string $job): OutputHandler
    {
        $leap = function (string $started) use ($job): void {
            $this->ahead += $started === $job ? 2.0 : 0.0;
        };

        return new class ($leap) extends NullOutputHandler {
            /** @var callable(string):void */
            private $leap;

            public function __construct(callable $leap)
            {
                $this->leap = $leap;
            }

            public function onJobStart(string $jobName): void
            {
                ($this->leap)($jobName);
            }
        };
    }
}
