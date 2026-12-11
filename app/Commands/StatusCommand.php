<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\App\Commands\Concerns\EmitsStderr;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesDiagnosticFormat;
use Wtyd\Alfil\App\Commands\Concerns\WritesPayload;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Hooks\HookEventStatus;
use Wtyd\Alfil\Hooks\HooksDirectory;
use Wtyd\Alfil\Hooks\HookStatusInspector;
use Wtyd\Alfil\Hooks\HookStatusReport;
use Wtyd\Alfil\Output\Inspection\StatusJsonFormatter;

class StatusCommand extends Command
{
    use EmitsStderr;
    use ResolvesDiagnosticFormat;
    use WritesPayload;

    protected $signature = 'status
                            {--config= : Path to configuration file}
                            {--format= : Output format (text, json)}';

    protected $description = 'Show the status of installed hooks and their synchronization with the configuration';

    private ConfigurationParser $parser;

    private HookStatusInspector $inspector;

    public function __construct(ConfigurationParser $parser, HookStatusInspector $inspector)
    {
        parent::__construct();
        $this->parser = $parser;
        $this->inspector = $inspector;
    }

    public function handle(): int
    {
        $format = $this->resolveDiagnosticFormat();
        $configFile = strval($this->option('config'));

        try {
            $config = $this->parser->parse($configFile);

            $report = $this->inspector->inspect($config);
        } catch (\Throwable $e) {
            return $this->fail($format, $e->getMessage());
        }

        if ($format === 'json') {
            $this->writePayload((new StatusJsonFormatter())->format($report));
            return 0;
        }

        return $this->renderText($report);
    }

    private function renderText(HookStatusReport $report): int
    {
        $this->line('');
        $this->info('Alfil Status');
        $this->line('');

        // Hooks path status
        $directory = $report->getDirectory();
        if ($report->isHooksPathConfigured()) {
            $this->line("  hooks path: <fg=green>$directory</> (configured via core.hooksPath)");
        } elseif ($report->getHooksPathValue() !== '') {
            $this->line("  hooks path: <fg=yellow>" . $report->getHooksPathValue() . "</> (not $directory — run 'alfil hook' to fix)");
        } else {
            $this->line("  hooks path: <fg=red>not configured</> (run 'alfil hook' to install)");
        }
        if ($report->isLegacyDirectory()) {
            $this->line('  <fg=yellow>' . HooksDirectory::deprecationNotice() . '</>');
        }
        if ($report->hasLegacyLeftover()) {
            $this->line('  <fg=yellow>' . HooksDirectory::leftoverNotice() . '</>');
        }

        $this->line('');

        // Events table
        $events = $report->getEvents();

        if (empty($events)) {
            $this->line("  No hooks configured or installed.");
            return 0;
        }

        $rows = [];
        foreach ($events as $eventStatus) {
            $status = $this->formatStatus($eventStatus->getStatus());
            $targets = $this->formatTargets($eventStatus);
            $rows[] = [$eventStatus->getEvent(), $status, $targets];
        }

        $this->table(['Event', 'Status', 'Targets'], $rows);

        $stale = array_map(function (HookEventStatus $eventStatus): string {
            return $eventStatus->getEvent();
        }, array_values(array_filter($events, function (HookEventStatus $eventStatus): bool {
            return $eventStatus->callsRemovedBinary();
        })));
        if (!empty($stale)) {
            $this->line('');
            $verb = count($stale) === 1 ? 'calls' : 'call';
            $this->line(
                '  <fg=yellow>' . implode(', ', $stale) . "</> still $verb the githooks binary, removed in 4.0: "
                . "run 'alfil hook' to regenerate the scripts."
            );
        }

        $this->line('');
        $this->line("  Legend: <fg=green>synced</> = installed & configured, <fg=red>missing</> = configured but not installed, <fg=yellow>orphan</> = installed but not configured");

        return 0;
    }

    /**
     * Report a failure honouring the output format: a structured error on
     * stdout for `json` (so the payload stays parseable), the plain message
     * for `text`. Exit code is unchanged across formats.
     */
    private function fail(string $format, string $message): int
    {
        if ($format === 'json') {
            $this->writePayload(
                (string) json_encode(['version' => 1, 'error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        } else {
            $this->error($message);
        }

        return 1;
    }

    private function formatStatus(string $status): string
    {
        switch ($status) {
            case HookEventStatus::STATUS_SYNCED:
                return '<fg=green>synced</>';
            case HookEventStatus::STATUS_MISSING:
                return '<fg=red>missing</>';
            case HookEventStatus::STATUS_ORPHAN:
                return '<fg=yellow>orphan</>';
            default:
                return $status;
        }
    }

    private function formatTargets(HookEventStatus $eventStatus): string
    {
        $targets = $eventStatus->getTargets();

        if (empty($targets)) {
            return $eventStatus->getStatus() === HookEventStatus::STATUS_ORPHAN
                ? '(not in configuration)'
                : '—';
        }

        return implode(', ', $targets);
    }
}
