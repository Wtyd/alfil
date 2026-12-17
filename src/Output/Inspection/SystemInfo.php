<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\Inspection;

/**
 * Diagnostic model for `system:info`: detected CPUs and memory, the configured
 * number of processes (null when no usable v3 configuration was found) and the
 * memory the most demanding job used in the run history.
 *
 * Owns the single comparison that classifies the relationship between
 * `processes` and `cpus`, so the text renderer and the JSON formatter cannot
 * diverge on the boundary `processes === cpus`.
 */
final class SystemInfo
{
    public const STATUS_NO_CONFIG = 'no-config';
    public const STATUS_WARNING = 'warning';
    public const STATUS_TIP = 'tip';
    public const STATUS_OK = 'ok';

    private int $cpus;

    private ?int $processes;

    /** @var array{availableMb: ?int, totalMb: ?int} */
    private array $memory;

    private ?int $largestJobMb;

    /**
     * @param array{availableMb: ?int, totalMb: ?int} $memory what MemoryDetector reads
     * @param int|null $largestJobMb p95 of the peak of the job that uses the most memory
     */
    public function __construct(
        int $cpus,
        ?int $processes,
        array $memory = ['availableMb' => null, 'totalMb' => null],
        ?int $largestJobMb = null
    ) {
        $this->cpus = $cpus;
        $this->processes = $processes;
        $this->memory = $memory;
        $this->largestJobMb = $largestJobMb;
    }

    /** @return array{availableMb: ?int, totalMb: ?int} */
    public function getMemory(): array
    {
        return $this->memory;
    }

    public function getLargestJobMb(): ?int
    {
        return $this->largestJobMb;
    }

    /** The memory available to each process, when both are known. */
    public function getPerProcessMb(): ?int
    {
        $available = $this->memory['availableMb'];
        if ($available === null || $this->processes === null) {
            return null;
        }
        return intdiv($available, $this->processes);
    }

    public function getCpus(): int
    {
        return $this->cpus;
    }

    public function getProcesses(): ?int
    {
        return $this->processes;
    }

    public function status(): string
    {
        if ($this->processes === null) {
            return self::STATUS_NO_CONFIG;
        }

        if ($this->processes > $this->cpus || $this->exceedsMemory()) {
            return self::STATUS_WARNING;
        }

        if ($this->processes === 1) {
            return self::STATUS_TIP;
        }

        return self::STATUS_OK;
    }

    /**
     * Over-subscription warning message, or null when processes is within the
     * available CPUs (or no configuration was found).
     */
    public function warning(): ?string
    {
        if ($this->status() !== self::STATUS_WARNING) {
            return null;
        }

        if ($this->processes > $this->cpus) {
            return "'processes' ($this->processes) exceeds available CPUs ($this->cpus). This may saturate the machine.";
        }

        return "'processes' ($this->processes) times the memory of the largest job ($this->largestJobMb MB) exceeds"
            . " the available memory ({$this->memory['availableMb']} MB). Declare a 'memory-budget'.";
    }

    /**
     * As many copies of the most demanding job as processes would not fit in
     * the memory available. Unknown without a history or a memory reading.
     */
    private function exceedsMemory(): bool
    {
        $available = $this->memory['availableMb'];
        return $available !== null && $this->largestJobMb !== null
            && $this->processes * $this->largestJobMb > $available;
    }
}
