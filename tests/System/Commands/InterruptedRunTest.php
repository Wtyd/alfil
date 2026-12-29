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
                'overdue'  => ['jobs' => ['late', 'a', 'queued'], 'options' => ['processes' => 2]],
                'tests'  => ['jobs' => ['reports', 'a']],
                'again'  => ['jobs' => ['suite']],
                'after'  => ['jobs' => ['queued']],
            ],
            'jobs'  => [
                'a'      => $this->sleeper('a'),
                'b'      => $this->sleeper('b'),
                // SIGTERM is ignored by the whole tree: only SIGKILL ends it.
                'deaf'   => $this->sleeper('deaf', 'trap "" TERM;'),
                // Out of time once it is up, it does not end until the signal is sent.
                'late'   => [
                    'type'    => 'custom',
                    'timeout' => 1,
                    'script'  => "sh -c 'trap \"echo $$ > late.pid; while [ ! -e signalled ]; do sleep 0.01; done; exit\" TERM; "
                        . "echo up > late-is-up; sleep 30 & wait'",
                ],
                'queued' => ['type' => 'custom', 'script' => 'touch queued-ran'],
                'reports' => ['type' => 'custom', 'script' => 'true', 'junit' => 'junit.xml'],
                // Ends in the first pass and waits in the second.
                'suite'  => [
                    'type'   => 'custom',
                    'junit'  => 'junit.xml',
                    'script' => "if [ -e first-pass ]; then {$this->sleeper('suite')['script']}; fi; touch first-pass; "
                        . "echo '<testsuite><testcase name=\"t\"/></testsuite>' > junit.xml",
                ],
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
    public function the_jobs_die_with_the_run(
        array $arguments,
        array $running,
        array $signals,
        int $exitCode,
        bool $jobsToo = false,
        ?string $leapFile = null
    ): void {
        $command = $leapFile === null ? $this->alfil($arguments) : $this->clockedAlfil($arguments);
        $process = $this->interrupt($command, $running, $signals, $jobsToo, $leapFile);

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
            // As with Ctrl-C or a cancelled pipeline: the jobs are signalled at the same time.
            'flow, one after another · SIGTERM to the jobs too' => [['flow', 'serial'], ['a'], [15], 143, true],
            'flow, in parallel · SIGHUP to the jobs too'        => [['flow', 'two'], ['a', 'b'], [1], 129, true],
            'job · SIGTERM to the jobs too'                     => [['job', 'a'], ['a'], [15], 143, true],
            // Its cleanup lasts the whole grace period, which goes by once the rest have arrived.
            'a job that ignores SIGTERM, more signals meanwhile' =>
                [['flow', 'stubborn'], ['deaf'], [2, 2, 15], 130, false, 'signalled'],
        ];
    }

    /**
     * @test
     * @dataProvider reportedRuns
     * @param string[] $running
     */
    public function the_report_says_what_was_interrupted_and_what_never_ran(string $flow, array $running, bool $jobsToo): void
    {
        $process = $this->interrupt($this->alfil(['flow', $flow, '--format=json']), $running, [15], $jobsToo);

        $report = json_decode($process->getOutput(), true);
        $this->assertIsArray($report, $process->getOutput() . $process->getErrorOutput());
        $this->assertFalse($report['success']);
        $jobs = [];
        foreach ($report['jobs'] as $job) {
            $jobs[$job['name']] = [$job['success'], $job['skipped'], $job['killedReason'], $job['skipReason']];
        }
        ksort($jobs);
        $this->assertSame(array_fill_keys($running, [false, false, 'interrupted by SIGTERM', null]) + [
            'queued' => [true, true, null, 'interrupted by SIGTERM'],
        ], $jobs);
    }

    public function reportedRuns(): array
    {
        return [
            'in parallel · only Alfil gets it'       => ['two', ['a', 'b'], false],
            'in parallel · the jobs too'             => ['two', ['a', 'b'], true],
            'one after another · only Alfil gets it' => ['serial', ['a'], false],
            'one after another · the jobs too'       => ['serial', ['a'], true],
        ];
    }

    /**
     * Alfil waits for the job it is stopping. A signal that arrives meanwhile
     * finds the place of that job free.
     *
     * @test
     */
    public function nothing_starts_after_a_signal_that_finds_it_stopping_a_job(): void
    {
        $command = $this->clockedAlfil(['flow', 'overdue', '--format=json']);
        $process = $this->interrupt($command, ['a', 'late'], [15], false, 'late-is-up');

        $jobs = [];
        foreach (json_decode($process->getOutput(), true)['jobs'] as $job) {
            $jobs[$job['name']] = [$job['killedReason'], $job['skipReason']];
        }
        ksort($jobs);
        $this->assertSame([
            'a'      => ['interrupted by SIGTERM', null],
            'late'   => ['timeout of 1s exceeded', null],
            'queued' => [null, 'interrupted by SIGTERM'],
        ], $jobs);
    }

    /** @test */
    public function it_says_that_it_is_stopping_the_jobs_in_flight(): void
    {
        $process = $this->interrupt($this->alfil(['flow', 'two', '--format=json']), ['a', 'b'], [15]);

        $this->assertSame('✗ Interrupted by SIGTERM — terminating jobs in flight', trim($process->getErrorOutput()));
    }

    /**
     * @test
     * @dataProvider repeatedRuns
     * @param array<string, int>|string $stdout
     */
    public function a_repeated_run_reports_the_passes_that_ended(string $flow, string $running, $stdout): void
    {
        $process = $this->interrupt($this->alfil(['flow', $flow, '--repeat=3', '--format=json']), [$running], [15]);

        $report = json_decode($process->getOutput(), true);
        $reported = $report === null ? $process->getOutput() : [
            'passes'     => $report['repeat'],
            'stable'     => $report['summary']['stable'],
            'job passed' => $report['jobs'][0]['passed'],
            'job failed' => $report['jobs'][0]['failed'],
        ];
        $this->assertSame([143, $stdout], [$process->getExitCode(), $reported], $process->getErrorOutput());
    }

    public function repeatedRuns(): array
    {
        return [
            'stopped in the first pass · nothing to report' => ['tests', 'a', ''],
            'stopped in the second pass · the first one'    => [
                'again',
                'suite',
                ['passes' => 1, 'stable' => 1, 'job passed' => 1, 'job failed' => 0],
            ],
        ];
    }
}
