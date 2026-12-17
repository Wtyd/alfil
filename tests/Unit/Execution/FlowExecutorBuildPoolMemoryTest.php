<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\MemoryBudgetConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\ProcessPool;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * `FlowExecutor::buildProcessPool` wires 2D bin-packing admission only when the
 * flow declares a memory-budget AND at least one job has a short-form `memory:`
 * reservation (REQ-009 / REQ-020). See factors.md §4.
 *
 * `AdmissionContext::fits()` already tests the 1D/2D decision; this verifies the
 * gate that *connects* the budget to the pool. Kills the FlowExecutor:612 mutant
 * (TrueValue `$hasReservation = true` → `false`): with the mutant, a budgeted
 * flow with reservations would silently fall back to 1D (ignoring memory).
 */
class FlowExecutorBuildPoolMemoryTest extends UnitTestCase
{
    /** @test */
    public function pool_runs_2d_when_budget_and_a_reservation_are_present(): void
    {
        $jobs = [
            new CustomJob(new JobConfiguration('reserves', 'custom', ['script' => 'x', 'memory' => 600])),
            new CustomJob(new JobConfiguration('plain', 'custom', ['script' => 'y'])),
        ];
        $options = new OptionsConfiguration(
            false,
            2,
            null,
            'full',
            '',
            [],
            null,
            new MemoryBudgetConfiguration(1000, null) // binPackingReference = 1000
        );

        $pool = $this->buildPool($jobs, $options);

        $this->assertSame(1000, $pool->getMemoryBudget());
    }

    /** @test */
    public function pool_runs_1d_when_budget_present_but_no_reservation(): void
    {
        $jobs = [
            new CustomJob(new JobConfiguration('plain_a', 'custom', ['script' => 'x'])),
            new CustomJob(new JobConfiguration('plain_b', 'custom', ['script' => 'y'])),
        ];
        $options = new OptionsConfiguration(
            false,
            2,
            null,
            'full',
            '',
            [],
            null,
            new MemoryBudgetConfiguration(1000, null)
        );

        $pool = $this->buildPool($jobs, $options);

        $this->assertNull($pool->getMemoryBudget(), 'no reservation → 1D admission, budget not wired');
    }

    /**
     * @param \Wtyd\Alfil\Jobs\JobAbstract[] $jobs
     */
    /**
     * A job that declares no `memory:` reserves the p95 of its peak in the run
     * history, as long as the flow has a budget. Table: budget × declared ×
     * history of the job.
     *
     * @test
     * @dataProvider reservationsFromHistory
     */
    public function a_job_reserves_what_it_used_before(
        ?MemoryBudgetConfiguration $budget,
        array $declared,
        array $history,
        ?int $poolBudget,
        int $admittedTogether
    ): void {
        $jobs = [];
        foreach (['a', 'b'] as $name) {
            $jobs[] = new CustomJob(new JobConfiguration($name, 'custom', ['script' => 'x'] + ($declared[$name] ?? [])));
        }
        $options = new OptionsConfiguration(false, 2, null, 'full', '', [], null, $budget);

        $pool = $this->buildPool($jobs, $options, $history);
        $pool->enqueue($jobs);

        $this->assertSame($poolBudget, $pool->getMemoryBudget());
        $this->assertCount($admittedTogether, $pool->fillPool());
        $pool->terminateAll();
    }

    public function reservationsFromHistory(): array
    {
        $budget = new MemoryBudgetConfiguration(1000, null);
        $both = ['a' => 600, 'b' => 600];
        return [
            'no budget: the history is not read'    => [null, [], $both, null, 2],
            'budget, no history: cores only'        => [$budget, [], [], null, 2],
            'budget and history: they do not fit'   => [$budget, [], $both, 1000, 1],
            'budget and history: they fit'          => [$budget, [], ['a' => 400, 'b' => 600], 1000, 2],
            'the declared memory wins'              => [$budget, ['a' => ['memory' => 300]], $both, 1000, 2],
            'history of one job only'               => [$budget, [], ['a' => 600], 1000, 2],
        ];
    }

    /** @param array<string, int> $history */
    private function buildPool(array $jobs, OptionsConfiguration $options, array $history = []): ProcessPool
    {
        $executor = new class (new NullOutputHandler()) extends FlowExecutor {
            /** @var array<string, int> */
            public array $history = [];

            /** @param \Wtyd\Alfil\Jobs\JobAbstract[] $jobs */
            public function buildPoolForTest(array $jobs, OptionsConfiguration $options): ProcessPool
            {
                return $this->buildProcessPool(2, 2, $jobs, $options);
            }

            protected function jobMemoryHistory(): array
            {
                return $this->history;
            }
        };
        $executor->history = $history;

        return $executor->buildPoolForTest($jobs, $options);
    }
}
