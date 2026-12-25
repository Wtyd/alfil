<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

use Wtyd\Alfil\Execution\Memory\MemorySampler;
use Wtyd\Alfil\Execution\Memory\MemorySamplerFactory;

/**
 * One line on stderr every minute while jobs run, with each one's time and
 * memory. A job writes nothing to the log of a CI runner until it ends, so a
 * long one looks hung, and some runners cancel what stays silent.
 *
 * Wired to `--show-progress` in FlowResultRenderer::applyFormat().
 */
class Heartbeat
{
    public const INTERVAL_SECONDS = 60.0;

    /** @var resource */
    private $stream;

    private float $interval;

    private MemorySampler $sampler;

    private float $lastBeat = 0.0;

    private bool $color;

    /**
     * @param resource|null $stream Defaults to STDERR
     * @param bool $color Off with `--no-ansi` or `NO_COLOR`
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag) A configuration toggle, not a branching flag
     */
    public function __construct(
        $stream = null,
        float $interval = self::INTERVAL_SECONDS,
        ?MemorySampler $sampler = null,
        bool $color = true
    ) {
        $this->color = $color;
        $this->stream = $stream ?? STDERR;
        $this->interval = $interval;
        $this->sampler = $sampler ?? (new MemorySamplerFactory())->create();
    }

    public function start(float $now): void
    {
        $this->lastBeat = $now;
    }

    /**
     * @param array<string, array{pid: ?int, start: float}> $running by the name to show
     */
    public function tick(float $now, array $running): void
    {
        if ($running === [] || $now - $this->lastBeat < $this->interval) {
            return;
        }
        $this->lastBeat = $now;

        $memory = $this->sampler->sample(array_filter(array_map(static function (array $job): ?int {
            return $job['pid'];
        }, $running)));

        $jobs = [];
        foreach ($running as $name => $job) {
            $detail = self::duration($now - $job['start']);
            if (isset($memory[$name])) {
                $detail .= ', ' . self::memory($memory[$name]);
            }
            $jobs[] = "$name ($detail)";
        }
        fwrite($this->stream, '  ' . ($this->color ? "\e[36mRUN\e[0m" : 'RUN') . ' ' . implode(', ', $jobs) . "\n");
    }

    private static function duration(float $seconds): string
    {
        $seconds = (int) $seconds;
        if ($seconds < 60) {
            return "{$seconds}s";
        }
        if ($seconds < 3600) {
            return sprintf('%dm%02ds', intdiv($seconds, 60), $seconds % 60);
        }
        return sprintf('%dh%02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    private static function memory(int $megabytes): string
    {
        return $megabytes < 1024 ? "$megabytes MB" : number_format($megabytes / 1024, 1) . ' GB';
    }
}
