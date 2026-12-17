<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\Inspection;

/**
 * Serialise a {@see SystemInfo} as the `system:info --format=json` payload:
 * `{version, cpus, processes, memory{totalMb, availableMb, perProcessMb,
 * largestJobMb}, warning}`. `processes` is null when no usable v3 configuration
 * was found, and each memory field when it cannot be known; `warning` is null
 * unless the processes over-subscribe the CPUs or the memory.
 */
final class SystemInfoJsonFormatter
{
    public function format(SystemInfo $info): string
    {
        $data = [
            'version' => 2,
            'cpus' => $info->getCpus(),
            'processes' => $info->getProcesses(),
            'memory' => [
                'totalMb' => $info->getMemory()['totalMb'],
                'availableMb' => $info->getMemory()['availableMb'],
                'perProcessMb' => $info->getPerProcessMb(),
                'largestJobMb' => $info->getLargestJobMb(),
            ],
            'warning' => $info->warning(),
        ];

        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
