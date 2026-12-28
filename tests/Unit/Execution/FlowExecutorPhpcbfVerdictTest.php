<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Doubles\GitStagerFake;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\PhpcbfJob;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * BUG-50 — phpcbf's exit code changed meaning in PHPCS 4, so the verdict and
 * the re-stage cannot hang on it alone. Each row replays what phpcbf really
 * printed and exited with (fixtures/phpcbf/<major>-<case>.txt, measured with
 * phpcbf 3.13.6 and 4.0.4, PSR12) through the executor.
 *
 * Factors: major version (3, 4) × outcome (nothing to fix, all fixed, fixed
 * with non-fixable left, only non-fixable, fixer failed, fixed part and failed
 * the rest, process error); and, when phpcbf did not run, who ended with its
 * exit codes 1 and 2 × whether it said something.
 * Invariants: the verdict is the same in both versions for the same outcome;
 * what was fixed is re-staged whatever the exit code; what printed anything but
 * the report was not phpcbf, and is KO.
 *
 * @requires OS Linux|Darwin
 */
class FlowExecutorPhpcbfVerdictTest extends UnitTestCase
{
    public function outcomeProvider(): array
    {
        // [major, case, exit code, OK, fix applied (re-staged)]
        return [
            '3 nothing to fix'             => [3, 'clean', 0, true, false],
            '4 nothing to fix'             => [4, 'clean', 0, true, false],
            '3 all fixed'                  => [3, 'fixed', 1, true, true],
            '4 all fixed'                  => [4, 'fixed', 0, true, true],
            '3 fixed, non-fixable left'    => [3, 'fixed_nonfix', 1, true, true],
            '4 fixed, non-fixable left'    => [4, 'fixed_nonfix', 2, true, true],
            '3 only non-fixable'           => [3, 'nonfix', 0, true, false],
            '4 only non-fixable'           => [4, 'nonfix', 2, true, false],
            '3 fixer failed'               => [3, 'failed', 2, false, false],
            '4 fixer failed'               => [4, 'failed', 5, false, false],
            '3 fixed part, failed the rest' => [3, 'partial', 2, false, true],
            '4 fixed part, failed the rest' => [4, 'partial', 5, false, true],
            '3 process error'              => [3, 'error', 3, false, false],
            '4 process error'              => [4, 'error', 16, false, false],
        ];
    }

    /**
     * @test
     * @dataProvider outcomeProvider
     */
    public function the_verdict_and_the_restage_do_not_depend_on_the_version(
        int $major,
        string $case,
        int $exitCode,
        bool $expectedSuccess,
        bool $expectedFix
    ): void {
        $fixture = dirname(__DIR__) . "/Jobs/fixtures/phpcbf/$major-$case.txt";
        $this->assertFileExists($fixture);

        $this->assertVerdict('cat ' . escapeshellarg($fixture), $exitCode, $expectedSuccess, $expectedFix);
    }

    public function withoutReportProvider(): array
    {
        // [output, exit code, OK, fix applied (re-staged)]
        return [
            'make found no phpcbf'       => ["make: vendor/bin/phpcbf: No such file or directory\nmake: *** [Makefile:2: cbf] Error 127\n", 2, false, false],
            'the shell could not read it' => ["sh: 1: Syntax error: Unterminated quoted string\n", 2, false, false],
            'the container is stopped'   => ["Error response from daemon: container 4f1c is not running\n", 1, false, false],
            'silent, 1: fixed in PHPCS 3'  => ['', 1, true, true],
            'silent, 2: failed in PHPCS 3' => ['', 2, false, false],
        ];
    }

    /**
     * @test
     * @dataProvider withoutReportProvider
     */
    public function only_the_report_makes_a_success_of_an_exit_code_that_is_not_zero(
        string $output,
        int $exitCode,
        bool $expectedSuccess,
        bool $expectedFix
    ): void {
        $this->assertVerdict('printf %s ' . escapeshellarg($output), $exitCode, $expectedSuccess, $expectedFix);
    }

    private function assertVerdict(string $prints, int $exitCode, bool $expectedSuccess, bool $expectedFix): void
    {
        $stager = new GitStagerFake();
        $job = new PhpcbfJob(new JobConfiguration('phpcbf_src', 'phpcbf', [
            // What follows the executable in the command is never reached.
            'executable-path' => sprintf('%s; exit %d;', $prints, $exitCode),
            'paths' => ['src'],
        ]));

        $result = (new FlowExecutor(new NullOutputHandler(), $stager))
            ->execute(new FlowPlan('qa', [$job], new OptionsConfiguration()));

        $jobResult = $result->getJobResult('phpcbf_src');
        $this->assertNotNull($jobResult);
        $this->assertSame($exitCode, $jobResult->getExitCode(), 'The job ends with the exit code of the row');
        $this->assertSame($expectedSuccess, $jobResult->isSuccess(), 'Verdict');
        $this->assertSame($expectedFix, $jobResult->isFixApplied(), 'fixApplied');
        $this->assertSame($expectedFix, $stager->wasCalled(), 'Re-stage');
    }
}
