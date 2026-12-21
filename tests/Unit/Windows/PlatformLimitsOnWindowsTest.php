<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\Process\NullProcessTree;
use Wtyd\Alfil\Execution\Process\ProcessTerminator;
use Wtyd\Alfil\Execution\Process\ProcessTreeFactory;
use Wtyd\Alfil\Execution\Process\SignalTrap;
use Wtyd\Alfil\Utils\CpuDetector;
use Wtyd\Alfil\Utils\MemoryDetector;
use Wtyd\Alfil\Utils\Platform;

/**
 * What Windows does not have, against the real system: it is reported as
 * unavailable, never faked and never an error.
 *
 * Factor table: factors-windows.md, section E.
 *
 * @requires OS WIN
 */
class PlatformLimitsOnWindowsTest extends UnitTestCase
{
    use WindowsSandbox;

    protected function tearDown(): void
    {
        $this->removeSandbox();
    }

    /** @test */
    public function the_platform_is_windows(): void
    {
        $this->assertTrue(Platform::isWindows());
        $this->assertSame('\\', DIRECTORY_SEPARATOR);
        $this->assertSame('2>NUL', Platform::stderrRedirect());
    }

    /** @test */
    public function the_cpu_count_is_the_one_windows_publishes(): void
    {
        $published = getenv('NUMBER_OF_PROCESSORS');
        $this->assertNotFalse($published, 'Windows sets NUMBER_OF_PROCESSORS for every process');

        $this->assertSame((int) $published, (new CpuDetector())->detect());
        $this->assertGreaterThan(0, (int) $published);
    }

    /** @test */
    public function there_is_no_container_limit_on_the_cpus(): void
    {
        $this->assertNull((new CpuDetector())->cgroupLimit());
    }

    /** @test */
    public function the_memory_of_the_machine_is_not_reported(): void
    {
        $this->assertSame(['availableMb' => null, 'totalMb' => null], (new MemoryDetector())->detect());
    }

    /** @test */
    public function signals_are_not_available_and_arming_the_trap_does_nothing(): void
    {
        $trap = new SignalTrap();

        $this->assertFalse($trap->isAvailable());
        $trap->arm();
        $this->assertNull($trap->received());
        $trap->disarm();
        $this->assertNull($trap->received());
    }

    /** @test */
    public function there_is_no_process_tree_to_walk(): void
    {
        $tree = (new ProcessTreeFactory())->create();

        $this->assertInstanceOf(NullProcessTree::class, $tree);
        $this->assertFalse($tree->isAvailable());
        $this->assertSame('process tree not available on Windows', $tree->getUnavailableReason());
        $this->assertSame([], $tree->descendants((int) getmypid()));
    }

    /**
     * @test
     * Without signals the terminator has one way left, the stop of the process
     * itself; it says so and the process still ends.
     */
    public function the_terminator_stops_a_process_without_signals(): void
    {
        $this->makeSandbox('alfil-limits');
        $script = $this->write('wait.php', '<?php sleep(30);');
        $process = Process::fromShellCommandLine('php "' . $script . '"');
        $process->start();
        $this->assertTrue($process->isRunning());

        $terminator = new class ((new ProcessTreeFactory())->create()) extends ProcessTerminator {
            /** @var string[] */
            public array $warnings = [];

            protected function emitWarning(string $message): void
            {
                $this->warnings[] = $message;
            }
        };
        $start = microtime(true);
        $terminator->terminate([$process]);

        $this->assertFalse($process->isRunning());
        $this->assertLessThan(10, microtime(true) - $start);
        $this->assertSame(
            ['⚠ Process tree kill unavailable (ext-posix not loaded): falling back to Process::stop() on each job'],
            $terminator->warnings
        );
    }

    /**
     * @test
     * The reason `status` does not ask Windows whether a hook is executable.
     */
    public function chmod_does_not_make_a_script_executable(): void
    {
        $this->makeSandbox('alfil-limits');
        $hook = $this->write('pre-commit', "#!/bin/sh\n");
        $before = fileperms($hook) & 0777;

        chmod($hook, 0755);
        clearstatcache();

        $this->assertSame($before, fileperms($hook) & 0777);
        $this->assertFalse(is_executable($hook));
    }
}
