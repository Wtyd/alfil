<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Execution\ProcessPool;
use Wtyd\Alfil\Jobs\JobAbstract;
use Wtyd\Alfil\Jobs\PhpcsJob;

/**
 * FEAT-3 · Group D — needs-aware pool primitives.
 *
 * Covers the pool's bookkeeping that the executor uses to gate admission and
 * propagate skip reasons. Process-spawning paths (fillPool / startJob) are
 * exercised by the integration test suite — this file isolates the pure
 * primitives so they can be unit-tested fast.
 */
class ProcessPoolNeedsTest extends UnitTestCase
{
    /** @test */
    public function drainBlockedByFailedDeps_returns_empty_when_no_deps_have_failed(): void
    {
        $pool = $this->poolWith(
            ['eslint' => ['yarn-install']],
            [$this->buildJob('eslint')]
        );

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertSame([], $drained);
    }

    /** @test */
    public function drainBlockedByFailedDeps_skips_job_when_a_dep_failed(): void
    {
        $pool = $this->poolWith(
            ['eslint' => ['yarn-install']],
            [$this->buildJob('eslint')]
        );
        $pool->notifyResult('yarn-install', false, false);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertCount(1, $drained);
        $this->assertTrue($drained[0]->isSkipped());
        $this->assertSame('needs yarn-install failed', $drained[0]->getSkipReason());
        $this->assertSame('eslint', $drained[0]->getJobName());
        $this->assertSame([], $pool->getQueuedJobs(), 'Drained jobs leave the queue');
    }

    /** @test */
    public function drainBlockedByFailedDeps_skips_job_when_a_dep_was_skipped(): void
    {
        $pool = $this->poolWith(
            ['eslint' => ['yarn-install']],
            [$this->buildJob('eslint')]
        );
        $pool->notifyResult('yarn-install', false, true);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertCount(1, $drained);
        $this->assertSame('needs yarn-install was skipped', $drained[0]->getSkipReason());
    }

    /** @test */
    public function drainBlockedByFailedDeps_lists_multiple_failed_deps_in_one_message(): void
    {
        $pool = $this->poolWith(
            ['app' => ['compile', 'lint']],
            [$this->buildJob('app')]
        );
        $pool->notifyResult('compile', false, false);
        $pool->notifyResult('lint', false, false);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertCount(1, $drained);
        $this->assertSame('needs compile, lint failed', $drained[0]->getSkipReason());
    }

    /** @test */
    public function drainBlockedByFailedDeps_lists_multiple_skipped_deps_in_one_message(): void
    {
        $pool = $this->poolWith(
            ['app' => ['compile', 'lint']],
            [$this->buildJob('app')]
        );
        $pool->notifyResult('compile', false, true);
        $pool->notifyResult('lint', false, true);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertSame('needs compile, lint were skipped', $drained[0]->getSkipReason());
    }

    /** @test */
    public function drainBlockedByFailedDeps_mixes_failed_and_skipped_in_one_message(): void
    {
        $pool = $this->poolWith(
            ['app' => ['compile', 'lint']],
            [$this->buildJob('app')]
        );
        $pool->notifyResult('compile', false, false);
        $pool->notifyResult('lint', false, true);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertSame('needs compile failed, lint was skipped', $drained[0]->getSkipReason());
    }

    /** @test */
    public function drainBlockedByFailedDeps_cascades_through_chain(): void
    {
        // yarn-install fails → eslint propagates → lint-fix propagates.
        $pool = $this->poolWith(
            [
                'eslint'   => ['yarn-install'],
                'lint-fix' => ['eslint'],
            ],
            [
                $this->buildJob('eslint'),
                $this->buildJob('lint-fix'),
            ]
        );
        $pool->notifyResult('yarn-install', false, false);

        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertCount(2, $drained);
        // First call drains direct dependants only; cascading is per call.
        $names = array_map(fn($r) => $r->getJobName(), $drained);
        $this->assertContains('eslint', $names);
        // lint-fix is in the queue too; once eslint is in skippedJobs, lint-fix is
        // also drained on the same pass because the loop sees the updated set.
        $this->assertContains('lint-fix', $names);
    }

    /** @test */
    public function getWaitingByJob_returns_pending_blockers_per_queued_job(): void
    {
        $pool = $this->poolWith(
            [
                'eslint'   => ['yarn-install'],
                'phpstan'  => [],
                'lint-fix' => ['eslint'],
            ],
            [
                $this->buildJob('eslint'),
                $this->buildJob('phpstan'),
                $this->buildJob('lint-fix'),
            ]
        );

        $waiting = $pool->getWaitingByJob();

        $this->assertSame(['yarn-install'], $waiting['eslint']);
        $this->assertSame(['eslint'], $waiting['lint-fix']);
        $this->assertArrayNotHasKey('phpstan', $waiting);
    }

    /** @test */
    public function getWaitingByJob_excludes_failed_and_skipped_deps(): void
    {
        $pool = $this->poolWith(
            ['app' => ['fetch', 'compile', 'install']],
            [$this->buildJob('app')]
        );
        $pool->notifyResult('fetch', true, false);
        $pool->notifyResult('compile', false, true);

        $waiting = $pool->getWaitingByJob();

        // Only `install` is still pending. fetch is completed; compile is
        // skipped — that one would cause drainBlockedByFailedDeps to skip
        // `app`, but until then, waitingBy excludes both terminal states.
        $this->assertSame(['install'], $waiting['app']);
    }

    /**
     * BUG-48 · what drainStuck takes out of a queue nothing can admit any more.
     * A need is "in the run" when it is completed, queued or running; only the
     * jobs with a need outside the run are drained, so a job that can still
     * run behind them (FIFO head-blocking) keeps its place. With none of
     * those, the whole queue goes: nothing it waits for can change.
     *
     * Columns: needsByJob, queued jobs, completed jobs, expected drained (job => reason), expected left.
     */
    public function drainStuckProvider(): array
    {
        $budget = 'does not fit the cores or memory budget of the run';

        return [
            'empty queue'                         => [[], [], [], [], []],
            'need outside the run'                => [['b' => ['a']], ['b'], [], ['b' => 'needs a did not run'], []],
            'two needs outside the run'           => [
                ['b' => ['a', 'x']], ['b'], [], ['b' => 'needs a, x did not run'], [],
            ],
            'one need completed, one outside'     => [
                ['b' => ['a', 'x']], ['b'], ['a'], ['b' => 'needs x did not run'], [],
            ],
            'need queued stays, need out drained' => [
                ['b' => ['a'], 'c' => ['b']], ['b', 'c'], [], ['b' => 'needs a did not run'], ['c'],
            ],
            'runnable job behind a stuck head'    => [
                ['b' => ['a']], ['b', 'd'], [], ['b' => 'needs a did not run'], ['d'],
            ],
            'no need outside the run: all drained' => [
                ['c' => ['b']], ['b', 'c'], [], ['b' => $budget, 'c' => $budget], [],
            ],
            'need completed: budget reason'       => [['b' => ['a']], ['b'], ['a'], ['b' => $budget], []],
        ];
    }

    /**
     * @test
     * @dataProvider drainStuckProvider
     * @param array<string, string[]> $needsByJob
     * @param string[] $queued
     * @param string[] $completed
     * @param array<string, string> $expectedDrained
     * @param string[] $expectedLeft
     */
    public function drainStuck_drains_the_jobs_that_can_never_be_admitted(
        array $needsByJob,
        array $queued,
        array $completed,
        array $expectedDrained,
        array $expectedLeft
    ): void {
        $pool = $this->poolWith($needsByJob, array_map([$this, 'buildJob'], $queued));
        foreach ($completed as $name) {
            $pool->notifyResult($name, true, false);
        }

        $drained = [];
        foreach ($pool->drainStuck() as $result) {
            $this->assertTrue($result->isSkipped());
            $drained[$result->getJobName()] = $result->getSkipReason();
        }

        $this->assertSame($expectedDrained, $drained);
        $this->assertSame($expectedLeft, array_map(
            static fn (JobAbstract $job): string => $job->getName(),
            $pool->getQueuedJobs()
        ));
    }

    /** @test */
    public function a_job_drained_as_stuck_counts_as_skipped_for_the_jobs_that_need_it(): void
    {
        $pool = $this->poolWith(['b' => ['a'], 'c' => ['b']], [$this->buildJob('b'), $this->buildJob('c')]);

        $pool->drainStuck();
        $drained = $pool->drainBlockedByFailedDeps();

        $this->assertCount(1, $drained);
        $this->assertSame('c', $drained[0]->getJobName());
        $this->assertSame('needs b was skipped', $drained[0]->getSkipReason());
    }

    /**
     * @param array<string, string[]> $needsByJob
     * @param JobAbstract[] $jobs
     */
    private function poolWith(array $needsByJob, array $jobs): ProcessPool
    {
        $pool = new ProcessPool(10);
        $pool->enqueue($jobs);
        $pool->setNeedsByJob($needsByJob);
        return $pool;
    }

    private function buildJob(string $name): JobAbstract
    {
        return new PhpcsJob(new JobConfiguration($name, 'phpcs', []));
    }
}
