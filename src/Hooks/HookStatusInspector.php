<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Hooks;

use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Utils\Platform;

class HookStatusInspector
{
    private string $rootPath;

    public function __construct(string $rootPath)
    {
        $this->rootPath = $rootPath;
    }

    public function inspect(ConfigurationResult $config): HookStatusReport
    {
        // core.hooksPath takes no part in choosing the directory: it is what
        // gets compared against it, so a clone whose value still points at
        // the other one reads as "not configured — run 'alfil hook'".
        $directory = new HooksDirectory($this->rootPath);
        $inUse = $directory->inUse();
        $hooksDir = $directory->path($inUse);
        $hooksPathValue = $this->getGitHooksPath();
        $hooksPathConfigured = ($hooksPathValue === $inUse);

        $configuredEvents = [];
        $hooks = $config->getHooks();
        if ($hooks !== null) {
            foreach ($hooks->getAll() as $event => $refs) {
                $configuredEvents[$event] = array_map(function ($ref) {
                    return $ref->getTarget();
                }, $refs);
            }
        }

        $installedEvents = $this->getInstalledEvents($hooksDir);

        $events = $this->buildEventStatuses($configuredEvents, $installedEvents, $hooksDir);

        return new HookStatusReport(
            $hooksPathConfigured,
            $hooksPathValue,
            $events,
            $inUse,
            $directory->isLegacy(),
            $directory->hasLeftover()
        );
    }

    protected function getGitHooksPath(): string
    {
        $output = [];
        $exitCode = 0;
        exec('git config core.hooksPath ' . \Wtyd\Alfil\Utils\Platform::stderrRedirect(), $output, $exitCode);

        if ($exitCode !== 0 || empty($output)) {
            return '';
        }

        return trim($output[0]);
    }

    /**
     * Only regular files: git runs nothing else, and the directory may hold
     * what is not a hook (`.githooks/history/`, the run history until 4.0).
     *
     * @return string[]
     */
    private function getInstalledEvents(string $hooksDir): array
    {
        if (!is_dir($hooksDir)) {
            return [];
        }

        $files = scandir($hooksDir);
        if ($files === false) {
            return [];
        }

        return array_values(array_filter($files, function (string $file) use ($hooksDir): bool {
            return is_file($hooksDir . DIRECTORY_SEPARATOR . $file);
        }));
    }

    /**
     * @param array<string, string[]> $configuredEvents
     * @param string[] $installedEvents
     * @return HookEventStatus[]
     */
    private function buildEventStatuses(array $configuredEvents, array $installedEvents, string $hooksDir): array
    {
        $events = [];
        $processed = [];

        // Configured events
        foreach ($configuredEvents as $event => $targets) {
            $installed = in_array($event, $installedEvents, true);
            $executable = $installed && $this->gitCanRun($hooksDir . DIRECTORY_SEPARATOR . $event);
            $status = $installed ? HookEventStatus::STATUS_SYNCED : HookEventStatus::STATUS_MISSING;

            $eventStatus = new HookEventStatus($event, $status, $executable, $targets);
            $events[] = $installed ? $this->flagRemovedBinary($eventStatus, $hooksDir) : $eventStatus;
            $processed[] = $event;
        }

        // Orphan events (installed but not in config)
        foreach ($installedEvents as $event) {
            if (!in_array($event, $processed, true)) {
                $executable = $this->gitCanRun($hooksDir . DIRECTORY_SEPARATOR . $event);
                $events[] = $this->flagRemovedBinary(
                    new HookEventStatus($event, HookEventStatus::STATUS_ORPHAN, $executable),
                    $hooksDir
                );
            }
        }

        return $events;
    }

    /**
     * Windows has no execution bit: Git for Windows runs a hook through its
     * own `sh` whatever the file says, and `is_executable()` only knows
     * extensions such as `.exe`.
     */
    private function gitCanRun(string $hookFile): bool
    {
        return Platform::isWindows() || is_executable($hookFile);
    }

    /**
     * A script installed by 3.x calls the `githooks` binary, gone in 4.0: it
     * is still "synced" by name, but every trigger fails until `alfil hook`
     * regenerates it.
     */
    private function flagRemovedBinary(HookEventStatus $eventStatus, string $hooksDir): HookEventStatus
    {
        $path = $hooksDir . DIRECTORY_SEPARATOR . $eventStatus->getEvent();
        $script = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        return is_string($script) && RemovedBinary::isCalledBy($script)
            ? $eventStatus->withRemovedBinaryCall()
            : $eventStatus;
    }
}
