<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\App\Commands\Concerns\EmitsStderr;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesDiagnosticFormat;
use Wtyd\Alfil\App\Commands\Concerns\WritesPayload;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\History\RunHistoryReader;
use Wtyd\Alfil\Output\Inspection\SystemInfo;
use Wtyd\Alfil\Output\Inspection\SystemInfoJsonFormatter;
use Wtyd\Alfil\Utils\CpuDetector;
use Wtyd\Alfil\Utils\MemoryDetector;

class SystemInfoCommand extends Command
{
    use EmitsStderr;
    use ResolvesDiagnosticFormat;
    use WritesPayload;

    protected $signature = 'system:info
                            {--config= : Path to configuration file}
                            {--format= : Output format (text, json)}';

    protected $description = 'Show the CPUs and memory of the system and the configured processes';

    private ConfigurationParser $parser;

    private CpuDetector $cpuDetector;

    private MemoryDetector $memoryDetector;

    private RunHistoryReader $history;

    public function __construct(
        ConfigurationParser $parser,
        CpuDetector $cpuDetector,
        MemoryDetector $memoryDetector,
        RunHistoryReader $history
    ) {
        parent::__construct();
        $this->parser = $parser;
        $this->cpuDetector = $cpuDetector;
        $this->memoryDetector = $memoryDetector;
        $this->history = $history;
    }

    public function handle(): int
    {
        $cpus = $this->cpuDetector->detect();
        $format = $this->resolveDiagnosticFormat();

        [$processes, $parseError] = $this->resolveProcesses();
        $peaks = $this->history->peakMemoryP95ByJob();
        $info = new SystemInfo($cpus, $processes, $this->memoryDetector->detect(), $peaks === [] ? null : max($peaks));

        if ($format === 'json') {
            $this->writePayload((new SystemInfoJsonFormatter())->format($info));
            return 0;
        }

        return $this->renderText($info, $parseError);
    }

    /**
     * Resolve the configured number of processes from the v3 config.
     *
     * @return array{0: int|null, 1: bool} [processes (null when there is no
     *   config), parseError (true only when the config could not be parsed)]
     */
    private function resolveProcesses(): array
    {
        $configFile = strval($this->option('config'));
        try {
            $config = $this->parser->parse($configFile);
            return [$config->getGlobalOptions()->getProcesses(), false];
        } catch (\Throwable $e) {
            return [null, true];
        }
    }

    private function renderText(SystemInfo $info, bool $parseError): int
    {
        $cpus = $info->getCpus();
        $processes = $info->getProcesses();

        $this->line('');
        $this->info('System Information');
        $this->line('');
        $this->line("  Available CPUs:  $cpus (detected)");
        $this->renderMemory($info);

        if ($parseError) {
            $this->line('');
            $this->line("  No configuration file found. Set 'processes' in alfil.php to control CPU usage.");
        } elseif ($processes !== null) {
            $this->line("  Configured processes:  $processes");
            $this->line('');

            switch ($info->status()) {
                case SystemInfo::STATUS_WARNING:
                    $this->warn('  Warning: ' . $info->warning());
                    break;
                case SystemInfo::STATUS_TIP:
                    $this->line("  Tip: You have $cpus CPUs. Consider increasing 'processes' for parallel execution.");
                    break;
                default:
                    $this->line("  OK: $processes processes within $cpus available CPUs" . $this->memoryVerdict($info) . '.');
            }
        }

        $this->line('');
        return 0;
    }

    private function renderMemory(SystemInfo $info): void
    {
        $memory = $info->getMemory();
        if ($memory['totalMb'] !== null) {
            $available = $memory['availableMb'] === null ? '' : " ({$memory['availableMb']} MB available)";
            $this->line("  Memory:  {$memory['totalMb']} MB$available");
        }
        if ($info->getLargestJobMb() !== null) {
            $this->line("  Largest job:  {$info->getLargestJobMb()} MB (p95 of the run history)");
        }
    }

    private function memoryVerdict(SystemInfo $info): string
    {
        if ($info->getLargestJobMb() === null || $info->getPerProcessMb() === null) {
            return '';
        }
        return ", {$info->getPerProcessMb()} MB available for each";
    }
}
