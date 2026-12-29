<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

use Symfony\Component\Process\Process;
use Tests\Utils\ConfigurationFileBuilder;
use Wtyd\Alfil\Execution\Process\ProcessTreeFactory;

/**
 * Runs the real binary as a process and signals it while its jobs are running.
 * Each job of the fixture leaves the PID of a grandchild of Alfil in a file,
 * which is what has to be gone afterwards.
 */
trait InterruptedRunTrait
{
    use ProcessTreeFixtureTrait;

    private string $project = '';

    protected function makeProject(array $config): void
    {
        $this->project = sys_get_temp_dir() . '/alfil-interrupt-' . bin2hex(random_bytes(6));
        mkdir($this->project);
        file_put_contents("$this->project/alfil.php", (new ConfigurationFileBuilder(''))->setV3Config($config)->buildPhp());
    }

    protected function removeProject(): void
    {
        if ($this->project === '') {
            return;
        }
        foreach (glob("$this->project/*.pid") ?: [] as $pidFile) {
            $this->killIfAlive((int) file_get_contents($pidFile));
        }
        shell_exec('rm -rf ' . escapeshellarg($this->project));
    }

    /** A job that waits for a sleeper two levels below Alfil. */
    protected function sleeper(string $name, string $before = ''): array
    {
        return ['type' => 'custom', 'script' => "sh -c '$before sleep 30 & echo $! > $name.pid; wait; wait'"];
    }

    /** Alfil on a clock that leaps ten seconds when the project has that file with something written. */
    protected function clockedAlfil(array $arguments): array
    {
        return array_merge([PHP_BINARY, getcwd() . '/tests/Support/clocked-alfil.php'], $arguments);
    }

    /**
     * Once the signals are sent, the project has a file called `signalled`.
     *
     * @param string[] $command
     * @param string[] $running jobs that have to be running before the signal
     * @param int[] $signals the first one, and the rest while Alfil is stopping its jobs
     * @param bool $jobsToo the jobs get them at the same time
     * @param string|null $leapFile the one that {@see clockedAlfil()} looks for
     */
    protected function interrupt(
        array $command,
        array $running,
        array $signals,
        bool $jobsToo = false,
        ?string $leapFile = null
    ): Process {
        $process = new Process($command, $this->project, $leapFile === null ? null : ['ALFIL_LEAP_FILE' => $leapFile]);
        $process->setTimeout(30);
        $process->start();

        $deadline = microtime(true) + 10;
        foreach ($running as $name) {
            while ((string) @file_get_contents("$this->project/$name.pid") === '' && microtime(true) < $deadline) {
                usleep(10000);
            }
        }
        foreach ($signals as $position => $signal) {
            while ($position > 0 && $process->isRunning() && strpos($process->getErrorOutput(), 'Interrupted by') === false) {
                usleep(5000);
            }
            // Never signal a PID that is gone: 0 would be this very test run.
            $pid = $process->getPid();
            if ($process->isRunning() && $pid !== null) {
                $jobsToo ? $this->signalWithItsJobs($pid, $signal) : posix_kill($pid, $signal);
            }
        }
        file_put_contents("$this->project/signalled", 'yes');
        $process->wait();

        return $process;
    }

    /**
     * What a terminal does on Ctrl-C and a CI runner when it cancels: they signal
     * the whole group. Alfil is held meanwhile, so it always finds its jobs dead.
     */
    private function signalWithItsJobs(int $alfil, int $signal): void
    {
        $jobs = (new ProcessTreeFactory())->create()->descendants($alfil);
        posix_kill($alfil, SIGSTOP);
        foreach (array_merge([$alfil], $jobs) as $pid) {
            posix_kill($pid, $signal);
        }
        foreach ($jobs as $pid) {
            $this->assertProcessGone($pid, 'a job that got the signal too');
        }
        posix_kill($alfil, SIGCONT);
    }

    protected function assertNoSleeperLeft(string ...$names): void
    {
        foreach ($names as $name) {
            $this->assertProcessGone($this->readPidFile("$this->project/$name.pid"), "what job '$name' started");
        }
    }
}
