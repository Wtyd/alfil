<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * The time limits of a run, from the configuration or the command line to the
 * exit code. Only the clock is false: it moves 10 s each time it is read, so any
 * job takes longer than a limit of a few seconds.
 *
 * Factor table: factors-flow-options.md §2.
 */
class TimeBudgetTest extends SystemTestCase
{
    private const NEVER = 86400;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(FlowExecutor::class, new class (new NullOutputHandler()) extends FlowExecutor {
            private int $readings = 0;

            protected function now(): float
            {
                return parent::now() + 10 * ++$this->readings;
            }
        });
    }

    /**
     * @test
     * @dataProvider limits
     * @param array<string, int> $job keys of the job
     * @param array<string, int> $timeBudget the global one
     * @param array{warned: bool, failed: bool}|null $flowState
     * @param array<string, mixed> $own options of the flow
     */
    public function a_limit_decides_the_exit_code_only_when_it_is_crossed_and_on(
        string $command,
        array $job,
        array $timeBudget,
        int $exitCode,
        ?array $flowState,
        ?string $jobReason,
        array $own = []
    ): void {
        $job += ['type' => 'custom', 'script' => 'true'];
        $report = $this->runWithReport($command, $job, $timeBudget, $exitCode, $own);

        $flow = $report['timeBudget'];
        $this->assertSame($flowState, $flow === null ? null : ['warned' => $flow['warned'], 'failed' => $flow['failed']]);
        $this->assertSame($jobReason, $report['jobs'][0]['threshold']['reason'] ?? null);
        $this->assertSame([$jobReason === null, 0], [$report['jobs'][0]['success'], $report['jobs'][0]['exitCode']]);
    }

    public function limits(): array
    {
        $fail = ['fail-after' => 1];
        $never = ['fail-after' => self::NEVER];
        $failed = ['warned' => false, 'failed' => true];
        $reason = 'exceeded fail-after';

        return [
            // command, keys of the job, global time-budget, exit code, state of the flow budget, reason of the job, options of the flow
            'flow · config'                       => ['flow qa', [], $fail, 1, $failed, null],
            'flow · flag over the config'         => ['flow qa --fail-after=1', [], $never, 1, $failed, null],
            'flow · --warn-after keeps the other' => ['flow qa --warn-after=1', [], ['fail-after' => 2], 1, $failed, null],
            'flow · only warn-after'              => ['flow qa', [], ['warn-after' => 1], 0, ['warned' => true, 'failed' => false], null],
            'flow · not crossed'                  => ['flow qa', $never, $never, 0, ['warned' => false, 'failed' => false], null],
            'flow · its own over the global'      => ['flow qa', [], $never, 1, $failed, null, ['time-budget' => $fail]],
            'flow · its own, not crossed'         => ['flow qa', [], $fail, 0, ['warned' => false, 'failed' => false], null, ['time-budget' => $never]],
            'flow · global, others in the flow'   => ['flow qa', [], $fail, 1, $failed, null, ['fail-fast' => true]],
            'flow · limit of the job'             => ['flow qa', $fail, [], 1, null, $reason],
            'flow · --no-time-budget'             => ['flow qa --no-time-budget', $fail, $fail, 0, null, null],
            'flows · config'                      => ['flows qa', [], $fail, 1, $failed, null],
            'flows · flag over the config'        => ['flows qa --fail-after=1', [], $never, 1, $failed, null],
            'flows · --no-time-budget'            => ['flows qa --no-time-budget', $fail, $fail, 0, null, null],
            'job · config'                        => ['job slow', $fail, [], 1, null, $reason],
            'job · flag over the config'          => ['job slow --fail-after=1', $never, [], 1, null, $reason],
            'job · --no-time-budget'              => ['job slow --no-time-budget', $fail, [], 0, null, null],
        ];
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function turning_the_budgets_off_does_not_turn_the_timeout_off(string $command): void
    {
        // Ten readings of the clock: the process is up by the time the signal is sent.
        $job = ['type' => 'custom', 'script' => 'sleep 5', 'timeout' => 100];
        $report = $this->runWithReport("$command --no-time-budget --no-memory-budget", $job, [], 1);

        $this->assertSame('timeout of 100s exceeded', $report['jobs'][0]['killedReason']);
    }

    public function commands(): array
    {
        return ['flow' => ['flow qa'], 'flows' => ['flows qa'], 'job' => ['job slow']];
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, int> $timeBudget
     * @param array<string, mixed> $own
     * @return array<string, mixed>
     */
    private function runWithReport(string $command, array $job, array $timeBudget, int $exitCode, array $own = []): array
    {
        $dir = getcwd() . '/' . self::TESTS_PATH;
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions($timeBudget === [] ? [] : ['time-budget' => $timeBudget])
            ->setV3Flows(['qa' => ['jobs' => ['slow']] + ($own === [] ? [] : ['options' => $own])])
            ->setV3Jobs(['slow' => $job])
            ->buildInFileSystem();

        $this->artisan("$command --report-json=$dir/report.json --config=$dir/githooks.php")->assertExitCode($exitCode);

        return json_decode((string) file_get_contents("$dir/report.json"), true);
    }
}
