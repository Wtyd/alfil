<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution\Process;

/**
 * Takes note of the signal that asks Alfil to stop, so the run can end in an
 * orderly way instead of dying on the spot and leaving its jobs behind.
 *
 * The handler only writes the signal down. The loop that waits for the jobs
 * reads it and does the work; a second signal during that work changes
 * nothing, so it is never left half done.
 *
 * Without ext-pcntl (never there on Windows, optional elsewhere) nothing is
 * trapped and a signal kills the process as it always did. Signals are numeric
 * because the SIG* constants come from that same extension.
 */
class SignalTrap
{
    private const NAMES = [1 => 'SIGHUP', 2 => 'SIGINT', 15 => 'SIGTERM'];

    private ?int $received = null;

    /** @var array<int, callable|int> What each signal did before arm(). */
    private array $previous = [];

    private bool $previousAsync = false;

    public static function nameOf(int $signal): string
    {
        return self::NAMES[$signal] ?? "signal $signal";
    }

    public function isAvailable(): bool
    {
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
    }

    public function arm(): void
    {
        $this->received = null;
        if (!$this->isAvailable()) {
            return;
        }

        $this->previousAsync = pcntl_async_signals(true);
        foreach (array_keys(self::NAMES) as $signal) {
            $this->previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $signal): void {
                $this->received = $this->received ?? $signal;
            });
        }
    }

    public function disarm(): void
    {
        foreach ($this->previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        if ($this->isAvailable()) {
            pcntl_async_signals($this->previousAsync);
        }
        $this->previous = [];
    }

    /** The first signal received since arm(), or null. */
    public function received(): ?int
    {
        return $this->received;
    }
}
