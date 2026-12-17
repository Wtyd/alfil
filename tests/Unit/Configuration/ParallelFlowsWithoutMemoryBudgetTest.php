<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationChecker;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;

/**
 * Processes and memory-budget of each flow, its own or inherited. Meta-flows
 * run what their flows declare.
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
                'qa'      => ['jobs' => ['lint']] + ($flow === [] ? [] : ['options' => $flow]),
                'all'     => ['flows' => ['qa']],
            ],
            'jobs' => ['lint' => ['type' => 'custom', 'script' => 'true']],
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

    private function config(array $raw): ConfigurationResult
    {
        $file = tempnam(sys_get_temp_dir(), 'alfil') . '.php';
        file_put_contents($file, "<?php\nreturn " . var_export($raw, true) . ";\n");
        try {
            return (new ConfigurationParser())->parse($file);
        } finally {
            unlink($file);
        }
    }
}
