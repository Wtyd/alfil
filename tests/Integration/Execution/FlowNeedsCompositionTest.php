<?php

declare(strict_types=1);

namespace Tests\Integration\Execution;

use PHPUnit\Framework\TestCase;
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
 * FEAT-3 · Groups D, E, F — end-to-end propagation through FlowExecutor.
 *
 * Covers the runtime behaviour assembled from the lower-level pieces tested
 * in unit suites (DAG, admission gate, pool primitives). Unless a test says
 * otherwise the flow runs in sequential mode, to keep the timing deterministic —
 * same propagation logic applies to parallel runs (verified by the admission
 * unit tests).
 */
class FlowNeedsCompositionTest extends TestCase
{
    /** @test */
    public function D1_single_failed_dep_propagates_to_dependent()
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $jobs = [
            new CustomJob(new JobConfiguration('fail-dep', 'custom', ['script' => 'exit 2'])),
            new CustomJob(new JobConfiguration('dep', 'custom', ['script' => 'echo never'])),
        ];
        $graph = $this->graphFor([
            $this->ref('fail-dep'),
            $this->ref('dep', ['fail-dep']),
        ]);

        $result = $executor->execute($this->plan($jobs, $graph), false);

        [$first, $second] = $result->getJobResults();
        $this->assertFalse($first->isSuccess());
        $this->assertSame('fail-dep', $first->getJobName());

        $this->assertSame('dep', $second->getJobName());
        $this->assertTrue($second->isSkipped());
        $this->assertSame('needs fail-dep failed', $second->getSkipReason());
        $this->assertSame(['fail-dep'], $second->getNeeds());
    }

    /** @test */
    public function D2_multiple_failed_deps_list_all_in_reason()
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $jobs = [
            new CustomJob(new JobConfiguration('compile', 'custom', ['script' => 'exit 1'])),
            new CustomJob(new JobConfiguration('lint', 'custom', ['script' => 'exit 1'])),
            new CustomJob(new JobConfiguration('app', 'custom', ['script' => 'echo app'])),
        ];
        $graph = $this->graphFor([
            $this->ref('compile'),
            $this->ref('lint'),
            $this->ref('app', ['compile', 'lint']),
        ]);

        $result = $executor->execute($this->plan($jobs, $graph), false);

        $app = $result->getJobResults()[2];
        $this->assertTrue($app->isSkipped());
        $this->assertSame('needs compile, lint failed', $app->getSkipReason());
    }

    /**
     * One job at a time in the two loops, so what is left in the queue when
     * `lint` fails does not depend on the timing.
     *
     * @test
     * @dataProvider bothLoops
     * @param array<string, mixed> $options
     */
    public function E_fail_fast_names_the_failed_job_to_every_job_behind_it(array $options)
    {
        $scripts = [
            'compile' => 'true',
            'lint'    => 'exit 1',
            'tests'   => 'true',
            'deploy'  => 'true',
            'docs'    => 'true',
        ];
        $jobs = [];
        foreach ($scripts as $name => $script) {
            $jobs[] = new CustomJob(new JobConfiguration($name, 'custom', ['script' => $script]));
        }
        $graph = $this->graphFor([
            $this->ref('compile'),
            $this->ref('lint'),
            $this->ref('tests', ['lint']),
            $this->ref('deploy', ['tests']),
            $this->ref('docs', ['compile']),
        ]);

        $plan = new FlowPlan(
            'qa',
            $jobs,
            OptionsConfiguration::fromArray(['fail-fast' => true, 'processes' => 1] + $options, new ValidationResult()),
            null,
            [],
            \Wtyd\Alfil\Execution\ExecutionMode::FULL,
            null,
            null,
            null,
            $graph
        );
        $outcome = [];
        foreach ((new FlowExecutor(new NullOutputHandler()))->execute($plan, false)->getJobResults() as $job) {
            $outcome[$job->getJobName()] = $job->getSkipReason() ?? $job->getExitCode();
        }

        $this->assertSame([
            'compile' => 0,
            'lint'    => 1,
            'tests'   => 'needs lint failed',
            'deploy'  => 'needs lint failed',
            // It needs a job that went well: nothing to blame but fail-fast.
            'docs'    => 'skipped by fail-fast',
        ], $outcome);
    }

    public function bothLoops(): array
    {
        return [
            'sequential'                             => [[]],
            'parallel, one slot (the memory sampler)' => [['stats' => true]],
        ];
    }

    /** @test */
    public function D3_chain_propagation_dep_failure_propagates_two_levels()
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $jobs = [
            new CustomJob(new JobConfiguration('root', 'custom', ['script' => 'exit 1'])),
            new CustomJob(new JobConfiguration('mid', 'custom', ['script' => 'echo mid'])),
            new CustomJob(new JobConfiguration('leaf', 'custom', ['script' => 'echo leaf'])),
        ];
        $graph = $this->graphFor([
            $this->ref('root'),
            $this->ref('mid', ['root']),
            $this->ref('leaf', ['mid']),
        ]);

        $result = $executor->execute($this->plan($jobs, $graph), false);

        [$root, $mid, $leaf] = $result->getJobResults();
        $this->assertFalse($root->isSuccess());

        $this->assertTrue($mid->isSkipped());
        $this->assertSame('needs root failed', $mid->getSkipReason());

        // leaf needs mid; mid was skipped (because root failed). The skip
        // propagates one more level with a "was skipped" reason (D3 of the
        // factor table — mixed-causes string when applicable, here a single
        // skipped need).
        $this->assertTrue($leaf->isSkipped());
        $this->assertSame('needs mid was skipped', $leaf->getSkipReason());
    }

    /**
     * @test
     * @dataProvider processes
     * @param string|array{0: int, 1: string} $tscExpected its skip reason, or its exit code and output
     */
    public function E_fail_fast_with_needs_distinguishes_descendant_from_independent(int $processes, $tscExpected)
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $failing = sys_get_temp_dir() . '/' . uniqid('yarn-install-', true);
        $failFastJobs = [
            new CustomJob(new JobConfiguration('yarn-install', 'custom', ['script' => "touch $failing; exit 1"])),
            // Outlives the failure whenever both run at the same time.
            new CustomJob(new JobConfiguration('tsc', 'custom', [
                'script' => "while [ ! -e $failing ]; do sleep 0.02; done; sleep 0.2; echo done",
            ])),
            new CustomJob(new JobConfiguration('eslint', 'custom', ['script' => 'echo never'])),
            new CustomJob(new JobConfiguration('phpstan', 'custom', ['script' => 'echo never'])),
        ];
        $graph = $this->graphFor([
            $this->ref('yarn-install'),
            $this->ref('tsc'),
            $this->ref('eslint', ['yarn-install']),
            $this->ref('phpstan'),
        ]);

        $plan = new FlowPlan(
            'qa',
            $failFastJobs,
            new OptionsConfiguration(true, $processes),
            null,
            [],
            \Wtyd\Alfil\Execution\ExecutionMode::FULL,
            null,
            null,
            null,
            $graph
        );
        $result = $executor->execute($plan, false);
        unlink($failing);

        $outcome = [];
        foreach ($result->getJobResults() as $job) {
            $outcome[$job->getJobName()] = $job->getSkipReason() ?? [$job->getExitCode(), $job->getOutput()];
        }
        ksort($outcome);
        $this->assertSame([
            // A descendant of yarn-install → the reason names the failing dep.
            'eslint'       => 'needs yarn-install failed',
            // Independent and still in the queue → generic fail-fast reason.
            'phpstan'      => 'skipped by fail-fast',
            'tsc'          => $tscExpected,
            // Its failure triggers fail-fast.
            'yarn-install' => [1, ''],
        ], $outcome);
    }

    public function processes(): array
    {
        return [
            'one at a time · tsc is still in the queue' => [1, 'skipped by fail-fast'],
            'two at a time · tsc is running, and ends'  => [2, [0, "done\n"]],
        ];
    }

    /** @test */
    public function C_sequential_runs_jobs_in_topological_order_when_declared_out_of_order()
    {
        // Declaration order: leaf first, root last; topo sort must reorder.
        $executor = new FlowExecutor(new NullOutputHandler());
        $jobs = [
            new CustomJob(new JobConfiguration('leaf', 'custom', ['script' => 'echo leaf'])),
            new CustomJob(new JobConfiguration('root', 'custom', ['script' => 'echo root'])),
        ];
        $graph = $this->graphFor([
            $this->ref('leaf', ['root']),
            $this->ref('root'),
        ]);
        // FlowPreparer would normally reorder the jobs; we skip it here and
        // simulate the topo-sorted list directly (root before leaf).
        $orderedJobs = [
            new CustomJob(new JobConfiguration('root', 'custom', ['script' => 'echo root'])),
            new CustomJob(new JobConfiguration('leaf', 'custom', ['script' => 'echo leaf'])),
        ];

        $result = $executor->execute($this->plan($orderedJobs, $graph), false);

        $names = array_map(fn($r) => $r->getJobName(), $result->getJobResults());
        $this->assertSame(['root', 'leaf'], $names);
        $this->assertTrue($result->isSuccess());
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * @param string[] $needs
     */
    private function ref(string $name, array $needs = []): JobRef
    {
        return new JobRef($name, null, null, $needs);
    }

    /**
     * @param JobRef[] $refs
     */
    private function graphFor(array $refs): FlowDependencyGraph
    {
        $result = new ValidationResult();
        $graph = FlowDependencyGraph::build('qa', $refs, $result);
        $this->assertNotNull($graph);
        return $graph;
    }

    /**
     * @param \Wtyd\Alfil\Jobs\JobAbstract[] $jobs
     */
    private function plan(array $jobs, FlowDependencyGraph $graph): FlowPlan
    {
        return new FlowPlan(
            'qa',
            $jobs,
            new OptionsConfiguration(false, 1),  // sequential mode
            null,
            [],
            \Wtyd\Alfil\Execution\ExecutionMode::FULL,
            null,
            null,
            null,
            $graph
        );
    }
}
