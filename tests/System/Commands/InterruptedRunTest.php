<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Tests\Utils\Traits\InterruptedRunTrait;

/**
 * A signal that asks Alfil to stop takes its jobs with it. Before, Alfil died
 * on the spot and what the jobs had started went on running, reparented.
 *
 * Factor table: tests/Unit/Execution/Process/factors-interruption.md.
 */
class InterruptedRunTest extends TestCase
{
    use InterruptedRunTrait;

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('needs ext-pcntl');
        }
        $this->makeProject([
            'hooks' => ['pre-push' => ['one', 'after']],
            'flows' => [
                'one'    => ['jobs' => ['a']],
                'two'    => ['jobs' => ['a', 'b', 'queued'], 'options' => ['processes' => 2]],
                'serial' => ['jobs' => ['a', 'queued'], 'options' => ['processes' => 1]],
                'stubborn' => ['jobs' => ['deaf']],
                'tests'  => ['jobs' => ['reports', 'a']],
                'after'  => ['jobs' => ['queued']],
            ],
            'jobs'  => [
                'a'      => $this->sleeper('a'),
                'b'      => $this->sleeper('b'),
                // SIGTERM is ignored by the whole tree: only SIGKILL ends it.
                'deaf'   => $this->sleeper('deaf', 'trap "" TERM;'),
                'queued' => ['type' => 'custom', 'script' => 'touch queued-ran'],
                'reports' => ['type' => 'custom', 'script' => 'true', 'junit' => 'junit.xml'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    /**
     * @param string[] $arguments
     * @return string[]
     */
    private function alfil(array $arguments): array
    {
        return array_merge([PHP_BINARY, getcwd() . '/alfil'], $arguments);
    }

    /**
     * @test
     * @dataProvider interruptedRuns
     */
    public function the_jobs_die_with_the_run(array $arguments, array $running, array $signals, int $exitCode): void
    {
        $process = $this->interrupt($this->alfil($arguments), $running, $signals);

        $this->assertNoSleeperLeft(...$running);
        $this->assertSame($exitCode, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist("$this->project/queued-ran");
        $this->assertDirectoryDoesNotExist("$this->project/.alfil/history");
    }

    public function interruptedRuns(): array
    {
        return [
            'flow, one job · SIGTERM'              => [['flow', 'one'], ['a'], [15], 143],
            'flow, one job, agent hook · SIGTERM'  => [['flow', 'one', '--format=agent-hook'], ['a'], [15], 143],
            'flow, one after another · SIGHUP'     => [['flow', 'serial'], ['a'], [1], 129],
            'flow, in parallel · SIGINT'           => [['flow', 'two', '--save-history'], ['a', 'b'], [2], 130],
            'flow, memory sampled · SIGTERM'       => [['flow', 'one', '--stats'], ['a'], [15], 143],
            'flows · SIGHUP'                       => [['flows', 'two', 'after', '--processes=2'], ['a', 'b'], [1], 129],
            'job · SIGINT'                         => [['job', 'a'], ['a'], [2], 130],
            'hook:run, a second flow waits · SIGTERM' => [['hook:run', 'pre-push'], ['a'], [15], 143],
            'flow --repeat · SIGTERM'              => [['flow', 'tests', '--repeat=3'], ['a'], [15], 143],
            // Its cleanup lasts the whole grace period, so the rest arrive halfway.
            'a job that ignores SIGTERM, more signals meanwhile' => [['flow', 'stubborn'], ['deaf'], [2, 2, 15], 130],
        ];
    }

    /** @test */
    public function the_report_says_what_was_interrupted_and_what_never_ran(): void
    {
        $process = $this->interrupt($this->alfil(['flow', 'two', '--format=json']), ['a', 'b'], [15]);

        $report = json_decode($process->getOutput(), true);
        $this->assertIsArray($report, $process->getOutput());
        $this->assertFalse($report['success']);
        $jobs = [];
        foreach ($report['jobs'] as $job) {
            $jobs[$job['name']] = [$job['success'], $job['skipped'], $job['killedReason'], $job['skipReason']];
        }
        ksort($jobs);
        $this->assertSame([
            'a'      => [false, false, 'interrupted by SIGTERM', null],
            'b'      => [false, false, 'interrupted by SIGTERM', null],
            'queued' => [true, true, null, 'interrupted by SIGTERM'],
        ], $jobs);
        $this->assertStringContainsString('Interrupted by SIGTERM — terminating jobs in flight', $process->getErrorOutput());
    }
}
