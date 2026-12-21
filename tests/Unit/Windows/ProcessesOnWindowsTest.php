<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

use Tests\Doubles\OutputHandlerSpy;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;
use Wtyd\Alfil\Output\OutputHandler;

/**
 * Jobs run by the real executor under cmd.exe: exit code, both output
 * channels, the environment, and the death of everything a killed job started.
 *
 * The jobs are PHP scripts, so nothing here depends on what else the machine
 * has installed.
 *
 * Factor table: factors-windows.md, section C.
 *
 * @requires OS WIN
 */
class ProcessesOnWindowsTest extends UnitTestCase
{
    use WindowsSandbox;

    private const EMIT = '<?php fwrite(STDOUT, "out-marker\n"); fwrite(STDERR, "err-marker\n"); exit((int) ($argv[1] ?? 0));';

    protected function setUp(): void
    {
        $this->makeSandbox('alfil-proc');
    }

    protected function tearDown(): void
    {
        $this->removeSandbox();
    }

    /** @return array<string, array{0: int}> */
    public function loops(): array
    {
        return ['sequential' => [1], 'parallel' => [2]];
    }

    /**
     * @test
     * @dataProvider loops
     */
    public function a_job_ends_with_the_exit_code_of_its_script(int $processes): void
    {
        $emit = $this->write('emit.php', self::EMIT);

        $result = $this->execute($processes, [
            $this->job('passes', $this->php($emit, '0')),
            $this->job('fails', $this->php($emit, '3')),
        ]);

        $this->assertSame(0, $result->getJobResult('passes')->getExitCode());
        $this->assertTrue($result->getJobResult('passes')->isSuccess());
        $this->assertSame(3, $result->getJobResult('fails')->getExitCode());
        $this->assertFalse($result->getJobResult('fails')->isSuccess());
        $this->assertFalse($result->isSuccess());
    }

    /**
     * @test
     * @dataProvider loops
     */
    public function the_output_of_a_job_carries_both_channels(int $processes): void
    {
        $emit = $this->write('emit.php', self::EMIT);

        $result = $this->execute($processes, [
            $this->job('one', $this->php($emit, '1')),
            $this->job('other', $this->php($emit, '1')),
        ]);

        $output = $result->getJobResult('one')->getOutput();
        $this->assertStringContainsString('out-marker', $output);
        $this->assertStringContainsString('err-marker', $output);
    }

    /**
     * @test
     * The CI log of a failing `alfil job` showed no output on Windows: this is
     * the event that prints it, as the job writes.
     */
    public function the_output_reaches_the_handler_while_the_job_runs(): void
    {
        $emit = $this->write('emit.php', self::EMIT);
        $spy = new OutputHandlerSpy();

        $this->execute(1, [$this->job('fails', $this->php($emit, '1'))], $spy);

        $stdout = '';
        $stderr = '';
        foreach ($spy->outputs as $output) {
            $this->assertSame('fails', $output['job']);
            $output['isStderr'] ? $stderr .= $output['chunk'] : $stdout .= $output['chunk'];
        }
        $this->assertSame("out-marker\n", $this->lf($stdout));
        $this->assertSame("err-marker\n", $this->lf($stderr));
    }

    /**
     * @test
     * @dataProvider loops
     */
    public function a_job_reads_the_environment_alfil_gives_it(int $processes): void
    {
        $probe = $this->write('env.php', '<?php echo "mode=", getenv("ALFIL_EXECUTION_MODE"), ";base=", getenv("ALFIL_DIFF_BASE"), ";";');
        $job = $this->job('probe', $this->php($probe));
        $job->setEnvironment(['ALFIL_EXECUTION_MODE' => 'fast-branch', 'ALFIL_DIFF_BASE' => 'abc123']);

        $result = $this->execute($processes, [$job, $this->job('other', $this->php($probe))]);

        $this->assertStringContainsString('mode=fast-branch;base=abc123;', $result->getJobResult('probe')->getOutput());
    }

    /**
     * @test
     * @dataProvider loops
     */
    public function a_script_under_a_directory_with_spaces_runs(int $processes): void
    {
        $emit = $this->write('my tools/emit it.php', self::EMIT);

        $result = $this->execute($processes, [
            $this->job('spaced', $this->php($emit, '0')),
            $this->job('other', $this->php($emit, '0')),
        ]);

        $this->assertSame(0, $result->getJobResult('spaced')->getExitCode());
        $this->assertStringContainsString('out-marker', $result->getJobResult('spaced')->getOutput());
    }

    /**
     * @test
     * @group slow
     * @dataProvider loops
     *
     * I4. The job starts a process of its own that would write a file four
     * seconds later. Killed by its timeout after one, nothing writes it.
     */
    public function a_job_killed_by_its_timeout_takes_what_it_started_with_it(int $processes): void
    {
        $marker = $this->sandbox . DIRECTORY_SEPARATOR . 'grandchild-was-alive';
        $job = $this->job('stuck', $this->parentOf($marker, 30), ['timeout' => 1]);

        $start = microtime(true);
        $result = $this->execute($processes, [$job, $this->job('other', $this->php($this->write('emit.php', self::EMIT), '0'))]);

        $this->assertLessThan(15, microtime(true) - $start);
        $this->assertSame('timeout of 1s exceeded', $result->getJobResult('stuck')->getKilledReason());
        $this->assertFalse($result->getJobResult('stuck')->isSuccess());
        $this->assertTrue($result->getJobResult('other')->isSuccess());

        sleep(6);
        $this->assertFileDoesNotExist($marker, 'the process the job started outlived it');
    }

    /**
     * @test
     * @group slow
     *
     * The control of the test above: left alone, that process does write the
     * file. Without it, a fixture that never wrote anything would pass too.
     */
    public function left_alone_the_process_a_job_starts_does_its_work(): void
    {
        $marker = $this->sandbox . DIRECTORY_SEPARATOR . 'grandchild-was-alive';

        $result = $this->execute(1, [$this->job('quick', $this->parentOf($marker, 0))]);

        $this->assertSame(0, $result->getJobResult('quick')->getExitCode(), $result->getJobResult('quick')->getOutput());
        $deadline = microtime(true) + 15;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(200000);
        }
        $this->assertFileExists($marker);
    }

    /**
     * The command of a job that starts a process of its own, detached from the
     * job's pipes, and then stays for $parentSeconds.
     */
    private function parentOf(string $marker, int $parentSeconds): string
    {
        $grandchild = $this->write(
            'grandchild.php',
            '<?php sleep(4); file_put_contents($argv[1], "alive");'
        );
        $parent = $this->write('parent.php', <<<'PHP'
<?php
$nul = ['file', 'NUL', 'r'];
$out = ['file', 'NUL', 'w'];
$child = proc_open('php "' . $argv[1] . '" "' . $argv[2] . '"', [0 => $nul, 1 => $out, 2 => $out], $pipes);
if (!is_resource($child)) {
    fwrite(STDERR, "could not start the grandchild\n");
    exit(9);
}
sleep((int) $argv[3]);
PHP
        );

        return $this->php($parent, $grandchild, $marker, (string) $parentSeconds);
    }

    private function php(string $script, string ...$arguments): string
    {
        $command = 'php "' . $script . '"';
        foreach ($arguments as $argument) {
            $command .= ' "' . $argument . '"';
        }

        return $command;
    }

    /** @param array<string, mixed> $extra */
    private function job(string $name, string $script, array $extra = []): CustomJob
    {
        return new CustomJob(new JobConfiguration($name, 'custom', ['script' => $script] + $extra));
    }

    /** @param CustomJob[] $jobs */
    private function execute(int $processes, array $jobs, ?OutputHandler $handler = null): FlowResult
    {
        $plan = new FlowPlan('qa', $jobs, new OptionsConfiguration(false, $processes));

        return (new FlowExecutor($handler ?? new NullOutputHandler()))->execute($plan);
    }
}
