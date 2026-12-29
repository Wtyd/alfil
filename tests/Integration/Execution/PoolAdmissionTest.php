<?php

declare(strict_types=1);

namespace Tests\Integration\Execution;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * Two jobs share the machine only when what both ask for, cores and memory, fits
 * in what the flow has. The processes are real and say when they start and when
 * they end: what is checked is the schedule, not the accounts behind it.
 *
 * Factor table: factors-pool-admission.md.
 */
class PoolAdmissionTest extends TestCase
{
    private const TOGETHER = ['starts', 'starts', 'ends', 'ends'];

    private const ONE_BY_ONE = ['starts', 'ends', 'starts', 'ends'];

    private string $log;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/' . uniqid('pool-admission-', true);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
    }

    /**
     * @test
     * @dataProvider demands
     * @param array<string, mixed> $options
     * @param array<string, int> $first
     * @param array<string, int> $second
     * @param string[] $expected
     */
    public function two_jobs_run_together_only_when_both_fit(
        array $options,
        array $first,
        array $second,
        array $expected
    ): void {
        // Each job waits for the other one to start: for as long as it takes when
        // they have to meet, for a moment when they must not.
        $polls = $expected === self::TOGETHER ? 250 : 5;
        $script = "echo starts >> $this->log; i=0; "
            . "while [ \$i -lt $polls ] && [ \$(grep -c starts $this->log) -lt 2 ]; do i=\$((i+1)); sleep 0.02; done; "
            . "echo ends >> $this->log";
        $jobs = [
            new CustomJob(new JobConfiguration('first', 'custom', ['script' => $script] + $first)),
            new CustomJob(new JobConfiguration('second', 'custom', ['script' => $script] + $second)),
            // Gives the flow a second slot. Without it two jobs that do not fit
            // together get one, and the pool has nothing to decide.
            new CustomJob(new JobConfiguration('small', 'custom', ['script' => 'true'])),
        ];

        $plan = new FlowPlan('qa', $jobs, OptionsConfiguration::fromArray($options, new ValidationResult()));
        $result = (new FlowExecutor(new NullOutputHandler()))->execute($plan);

        $this->assertSame(3, $result->getPassedCount());
        $this->assertSame($expected, file($this->log, FILE_IGNORE_NEW_LINES));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, int>, 2: array<string, int>, 3: string[]}> */
    public function demands(): array
    {
        $memory = ['processes' => 3, 'memory-budget' => ['warn-above' => 200]];

        return [
            'cores == budget'              => [['processes' => 3], ['cores' => 2], ['cores' => 1], self::TOGETHER],
            'cores == budget + 1'          => [['processes' => 3], ['cores' => 2], ['cores' => 2], self::ONE_BY_ONE],
            'one job asks for more cores'  => [['processes' => 2], ['cores' => 5], ['cores' => 1], self::ONE_BY_ONE],
            'memory == budget'             => [$memory, ['memory' => 100], ['memory' => 100], self::TOGETHER],
            'memory == budget + 1'         => [$memory, ['memory' => 100], ['memory' => 101], self::ONE_BY_ONE],
            'one job asks for more memory' => [$memory, ['memory' => 500], ['memory' => 100], self::ONE_BY_ONE],
        ];
    }
}
