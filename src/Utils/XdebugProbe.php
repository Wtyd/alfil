<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Utils;

/**
 * Tells whether Xdebug is slowing Alfil's own process down. Only Alfil's
 * process: each tool a job starts handles its own Xdebug.
 */
class XdebugProbe
{
    /** The stderr line to print, or null when Xdebug is absent or off. */
    public function warning(): ?string
    {
        if (!$this->loaded()) {
            return null;
        }

        $version = $this->version();
        if (version_compare($version, '3.0.0', '<')) {
            return "⚠ Xdebug $version is loaded and slows Alfil down. Run Alfil with a PHP without it to go faster.";
        }

        $modes = $this->modes();
        if ($modes === []) {
            return null;
        }

        return sprintf(
            '⚠ Xdebug is on (mode: %s) and slows Alfil down. Run it with XDEBUG_MODE=off to go faster.',
            implode(',', $modes)
        );
    }

    /**
     * The active modes of Xdebug 3. Xdebug 3.1+ reports them itself; 3.0
     * only has XDEBUG_MODE, which wins over the ini setting.
     *
     * @return string[]
     */
    private function modes(): array
    {
        $reported = $this->reportedModes();
        if ($reported !== null) {
            return $reported;
        }

        $configured = $this->environmentMode() ?? $this->iniMode();
        $modes = array_map('trim', explode(',', $configured));

        return array_values(array_filter($modes, function (string $mode): bool {
            return $mode !== '' && $mode !== 'off';
        }));
    }

    protected function loaded(): bool
    {
        return extension_loaded('xdebug');
    }

    protected function version(): string
    {
        return (string) phpversion('xdebug');
    }

    /** @return string[]|null null when this Xdebug cannot report its modes (3.0) */
    protected function reportedModes(): ?array
    {
        if (!function_exists('xdebug_info')) {
            return null;
        }
        /** @var string[] */
        return xdebug_info('mode');
    }

    protected function environmentMode(): ?string
    {
        $mode = getenv('XDEBUG_MODE');

        return $mode === false ? null : $mode;
    }

    protected function iniMode(): string
    {
        return (string) ini_get('xdebug.mode');
    }
}
