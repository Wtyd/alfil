<?php

declare(strict_types=1);

namespace Tests\Unit\Execution\Process;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Execution\Process\SignalTrap;

/**
 * Factor table: tests/Unit/Execution/Process/factors-interruption.md.
 */
class SignalTrapTest extends TestCase
{
    private SignalTrap $trap;

    /** @var int[] Signals that did reach the handler this test installed. */
    private array $outside = [];

    private bool $async = false;

    protected function setUp(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            $this->markTestSkipped('needs ext-pcntl and ext-posix');
        }
        $this->trap = new SignalTrap();
        $this->async = pcntl_async_signals(true);
        foreach ([1, 2, 15] as $signal) {
            pcntl_signal($signal, function (int $signal): void {
                $this->outside[] = $signal;
            });
        }
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_signal')) {
            $this->trap->disarm();
            foreach ([1, 2, 15] as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }
            pcntl_async_signals($this->async);
        }
    }

    /**
     * @test
     * @dataProvider signals
     */
    public function it_notes_the_signal_and_gives_it_back_when_disarmed(int $signal, string $name): void
    {
        $this->trap->arm();
        $this->assertNull($this->trap->received());

        posix_kill(getmypid(), $signal);
        $this->assertSame($signal, $this->trap->received());
        $this->assertSame([], $this->outside);
        $this->assertSame($name, SignalTrap::nameOf($signal));

        $this->trap->disarm();
        posix_kill(getmypid(), $signal);
        $this->assertSame([$signal], $this->outside);
    }

    public function signals(): array
    {
        return ['hang up' => [1, 'SIGHUP'], 'ctrl-c' => [2, 'SIGINT'], 'terminate' => [15, 'SIGTERM']];
    }

    /** @test */
    public function the_first_signal_is_the_one_that_counts(): void
    {
        $this->trap->arm();

        posix_kill(getmypid(), 2);
        posix_kill(getmypid(), 15);

        $this->assertSame(2, $this->trap->received());
    }

    /** @test A flow may run after another one in the same process (a hook, --repeat). */
    public function arming_again_forgets_what_came_before(): void
    {
        $this->trap->arm();
        posix_kill(getmypid(), 2);
        $this->trap->disarm();
        $this->assertSame(2, $this->trap->received(), 'still readable after disarm()');

        $this->trap->arm();

        $this->assertNull($this->trap->received());
    }

    /** @test */
    public function without_the_extension_nothing_is_trapped_and_nothing_fails(): void
    {
        $trap = new class extends SignalTrap {
            public function isAvailable(): bool
            {
                return false;
            }
        };
        $trap->arm();

        posix_kill(getmypid(), 15);
        $trap->disarm();

        $this->assertNull($trap->received());
        $this->assertSame([15], $this->outside);
    }

    /** @test */
    public function a_signal_without_a_name_is_named_by_its_number(): void
    {
        $this->assertSame('signal 10', SignalTrap::nameOf(10));
    }
}
