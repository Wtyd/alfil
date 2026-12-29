<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Utils\Traits\InterruptedRunTrait;

/**
 * A job that runs past its `timeout` dies with everything it started, and every
 * format says that it was killed and why. The second goes by at once when the job
 * is up.
 *
 * Factor table: tests/Unit/Execution/factors-timeout.md.
 */
class JobTimeoutTest extends TestCase
{
    use InterruptedRunTrait;

    private const REASON = 'timeout of 1s exceeded';

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        $this->makeProject([
            'flows' => ['qa' => ['jobs' => ['stuck', 'fine']]],
            'jobs'  => [
                'stuck' => $this->sleeper('stuck', 'trap "echo yes > stopped; exit" TERM;') + ['timeout' => 1],
                // In parallel, still running when the other one is killed.
                'fine'  => ['type' => 'custom', 'script' => 'while [ ! -e stopped ]; do sleep 0.01; done'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    /**
     * @test
     * @dataProvider formats
     */
    public function the_report_says_that_the_job_was_killed(string $format, int $processes, int $exitCode, string $expected): void
    {
        $process = new Process(
            $this->clockedAlfil(['flow', 'qa', "--format=$format", "--processes=$processes"]),
            $this->project,
            ['ALFIL_LEAP_FILE' => 'stuck.pid']
        );
        $process->setTimeout(20);
        $process->run();

        $this->assertNoSleeperLeft('stuck');
        $this->assertSame($exitCode, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString($expected, $process->getOutput());
    }

    public function formats(): array
    {
        return [
            'text · sequential'       => ['text', 1, 1, 'Job killed: ' . self::REASON],
            'text · parallel'         => ['text', 2, 1, 'Job killed: ' . self::REASON],
            'json · parallel'         => ['json', 2, 1, '"killedReason": "' . self::REASON . '"'],
            'junit · sequential'      => ['junit', 1, 1, 'stuck killed: ' . self::REASON],
            'agent-hook · sequential' => ['agent-hook', 1, 0, 'Job killed: ' . self::REASON],
        ];
    }
}
