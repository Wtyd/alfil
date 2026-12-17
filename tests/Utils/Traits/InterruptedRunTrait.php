<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

use Symfony\Component\Process\Process;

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
        file_put_contents("$this->project/alfil.php", "<?php\nreturn " . var_export($config, true) . ";\n");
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

    /**
     * @param string[] $command
     * @param string[] $running jobs that have to be running before the signal
     * @param int[] $signals sent one after the other, 100 ms apart
     */
    protected function interrupt(array $command, array $running, array $signals): Process
    {
        $process = new Process($command, $this->project);
        $process->setTimeout(30);
        $process->start();

        $deadline = microtime(true) + 10;
        foreach ($running as $name) {
            while ((string) @file_get_contents("$this->project/$name.pid") === '' && microtime(true) < $deadline) {
                usleep(10000);
            }
        }
        foreach ($signals as $signal) {
            // Never signal a PID that is gone: 0 would be this very test run.
            $pid = $process->getPid();
            if ($process->isRunning() && $pid !== null) {
                posix_kill($pid, $signal);
            }
            usleep(100000);
        }
        $process->wait();

        return $process;
    }

    protected function assertNoSleeperLeft(string ...$names): void
    {
        foreach ($names as $name) {
            $this->assertProcessGone($this->readPidFile("$this->project/$name.pid"), "what job '$name' started");
        }
    }
}
