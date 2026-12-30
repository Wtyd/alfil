<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationChecker;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;

/**
 * Processes and memory-budget of each flow, its own or inherited, and whether
 * two of its jobs can run at the same time. Meta-flows run what their flows
 * declare.
 */
class ParallelFlowsWithoutMemoryBudgetTest extends UnitTestCase
{
    private const BUDGET = ['warn-above' => 4000];

    /**
     * @test
     * @dataProvider flows
     */
    public function it_names_the_flows_that_admit_jobs_by_cores_alone(array $global, array $flow, array $expected): void
    {
        $config = $this->config([
            'flows' => [
                'options' => $global,
                'qa'      => ['jobs' => ['lint', 'test']] + ($flow === [] ? [] : ['options' => $flow]),
                'all'     => ['flows' => ['qa']],
            ],
            'jobs' => $this->jobs(['lint', 'test']),
        ]);

        $this->assertSame([], $config->getValidation()->getErrors());
        $this->assertSame($expected, (new ConfigurationChecker())->parallelFlowsWithoutMemoryBudget($config));
    }

    public function flows(): array
    {
        return [
            'one process'                          => [[], [], []],
            'two processes, no budget'             => [['processes' => 2], [], ['qa']],
            'two processes and a budget'           => [['processes' => 2, 'memory-budget' => self::BUDGET], [], []],
            'the flow runs one at a time'          => [['processes' => 4], ['processes' => 1], []],
            'the flow runs two at a time'          => [[], ['processes' => 2], ['qa']],
            'the flow brings its own budget'       => [['processes' => 4], ['memory-budget' => self::BUDGET], []],
            'the flow inherits the global budget'  => [['memory-budget' => self::BUDGET], ['processes' => 2], []],
        ];
    }

    /**
     * @test
     * @dataProvider jobsOfTheFlow
     */
    public function it_names_a_flow_only_when_two_of_its_jobs_can_run_at_the_same_time(array $jobs, array $expected): void
    {
        $config = $this->config([
            'flows' => ['options' => ['processes' => 4], 'qa' => ['jobs' => $jobs]],
            'jobs'  => $this->jobs(['a', 'b', 'c', 'd']),
        ]);

        $this->assertSame([], $config->getValidation()->getErrors());
        $this->assertSame($expected, (new ConfigurationChecker())->parallelFlowsWithoutMemoryBudget($config));
    }

    public function jobsOfTheFlow(): array
    {
        $needs = static function (string $job, string ...$needs): array {
            return ['job' => $job, 'needs' => $needs];
        };

        return [
            'one job'                          => [['a'], []],
            'two loose jobs'                   => [['a', 'b'], ['qa']],
            'chain of two'                     => [['a', $needs('b', 'a')], []],
            'chain of three'                   => [['a', $needs('b', 'a'), $needs('c', 'b')], []],
            'chain declared backwards'         => [[$needs('c', 'b'), $needs('b', 'a'), 'a'], []],
            'chain with a redundant need'      => [['a', $needs('b', 'a'), $needs('c', 'a', 'b')], []],
            'chain and a loose job'            => [['a', $needs('b', 'a'), 'c'], ['qa']],
            'two jobs wait for the same one'   => [['a', $needs('b', 'a'), $needs('c', 'a')], ['qa']],
            'one job waits for two'            => [['a', 'b', $needs('c', 'a', 'b')], ['qa']],
            'diamond'                          => [['a', $needs('b', 'a'), $needs('c', 'a'), $needs('d', 'b', 'c')], ['qa']],
        ];
    }

    /** @test A flow that is not named does not end the look at the ones declared after it. */
    public function a_flow_with_a_single_job_does_not_hide_the_one_declared_after_it(): void
    {
        $config = $this->config([
            'flows' => [
                'options' => ['processes' => 4],
                'one'     => ['jobs' => ['a']],
                'qa'      => ['jobs' => ['a', 'b']],
            ],
            'jobs' => $this->jobs(['a', 'b']),
        ]);

        $this->assertSame([], $config->getValidation()->getErrors());
        $this->assertSame(['qa'], (new ConfigurationChecker())->parallelFlowsWithoutMemoryBudget($config));
    }

    /** @param string[] $names */
    private function jobs(array $names): array
    {
        return array_fill_keys($names, ['type' => 'custom', 'script' => 'true']);
    }

    private function config(array $raw): ConfigurationResult
    {
        $file = sys_get_temp_dir() . '/alfil-' . uniqid('', true) . '.php';
        file_put_contents($file, (new ConfigurationFileBuilder(''))->setV3Config($raw)->buildPhp());
        try {
            return (new ConfigurationParser())->parse($file);
        } finally {
            unlink($file);
        }
    }
}
