<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\InterruptedRunTrait;

/**
 * 4.2 — the binary takes its jobs with it when a signal stops it. Up to 4.1 it
 * died on the spot: the jobs went on running, reparented, and a structured
 * format left an empty stdout.
 *
 * @group release
 */
class InterruptedRunReleaseTest extends ReleaseTestCase
{
    use InterruptedRunTrait;

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('needs ext-pcntl');
        }
        parent::setUp();
        $this->makeProject([
            'flows' => [
                'parallel' => ['options' => ['processes' => 2], 'jobs' => ['a', 'b']],
                'serial'   => ['options' => ['processes' => 1], 'jobs' => ['a', 'b']],
            ],
            'jobs'  => ['a' => $this->sleeper('a'), 'b' => $this->sleeper('b')],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
        parent::tearDown();
    }

    /**
     * The signal arrives while a job out of time is being stopped, which leaves
     * a free place for the one in the queue.
     *
     * @test
     */
    public function phar_starts_nothing_after_the_signal(): void
    {
        $this->removeProject();
        $this->makeProject([
            'flows' => ['qa' => ['options' => ['processes' => 2], 'jobs' => ['late', 'a', 'deploy']]],
            'jobs'  => [
                'late'   => [
                    'type'    => 'custom',
                    'timeout' => 1,
                    'script'  => "sh -c 'trap \"echo $$ > late.pid; sleep 0.5; exit\" TERM; sleep 30 & wait'",
                ],
                'a'      => $this->sleeper('a'),
                'deploy' => ['type' => 'custom', 'script' => 'touch deployed'],
            ],
        ]);

        $process = $this->interrupt(
            [(string) realpath($this->alfil), 'flow', 'qa', '--format=json'],
            ['a', 'late'],
            [15]
        );

        $jobs = json_decode($process->getOutput(), true)['jobs'] ?? [];
        $this->assertSame('interrupted by SIGTERM', array_column($jobs, 'skipReason', 'name')['deploy'] ?? null, $process->getOutput());
        $this->assertFileDoesNotExist("$this->project/deployed");
    }

    /**
     * @test
     * @dataProvider stoppedRuns
     * @param string[] $running
     */
    public function phar_takes_its_jobs_with_it_when_a_signal_stops_it(string $flow, array $running, bool $jobsToo): void
    {
        $process = $this->interrupt(
            [(string) realpath($this->alfil), 'flow', $flow, '--format=json'],
            $running,
            [15],
            $jobsToo
        );

        $this->assertNoSleeperLeft(...$running);
        $this->assertSame(143, $process->getExitCode());
        $report = json_decode($process->getOutput(), true);
        $this->assertIsArray($report, $process->getOutput());
        $this->assertSame('interrupted by SIGTERM', $report['jobs'][0]['killedReason']);
    }

    public function stoppedRuns(): array
    {
        return [
            'in parallel · only Alfil gets it' => ['parallel', ['a', 'b'], false],
            'one after another · the jobs too' => ['serial', ['a'], true],
        ];
    }
}
