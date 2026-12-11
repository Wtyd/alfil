<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\Inspection;

use Wtyd\Alfil\Hooks\HookStatusReport;

/**
 * Serialise a {@see HookStatusReport} as the `status --format=json` payload.
 *
 * Targets are emitted raw (the text renderer's placeholders — `—` and
 * `(not in configuration)` — are presentation, not data).
 */
final class StatusJsonFormatter
{
    public function format(HookStatusReport $report): string
    {
        $events = [];
        foreach ($report->getEvents() as $event) {
            $events[] = [
                'event' => $event->getEvent(),
                'status' => $event->getStatus(),
                'executable' => $event->isExecutable(),
                'targets' => $event->getTargets(),
                // Additive in 4.0: the script calls the removed `githooks` binary.
                'callsRemovedBinary' => $event->callsRemovedBinary(),
            ];
        }

        $data = [
            'version' => 1,
            'hooksPath' => [
                'configured' => $report->isHooksPathConfigured(),
                'value' => $report->getHooksPathValue(),
                // Additive in 4.1: the hooks directory in use, and whether it
                // is the deprecated `.githooks` of an installation made before.
                'directory' => $report->getDirectory(),
                'legacy' => $report->isLegacyDirectory(),
            ],
            'events' => $events,
        ];

        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
