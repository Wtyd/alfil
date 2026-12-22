<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Configuration;

/**
 * `sebastian/phpcpd` is abandoned on Packagist; phpcpd-next (`phpcpd-next/phpcpd`)
 * is its maintained successor and installs the same `vendor/bin/phpcpd`, so a
 * `type: phpcpd` job keeps working after the swap. Read from Composer's
 * `installed.json` instead of `phpcpd --version`: no process to launch.
 */
final class AbandonedPhpcpd
{
    public const PACKAGE = 'sebastian/phpcpd';

    public const SUCCESSOR = 'phpcpd-next/phpcpd';

    /** A deprecation when a phpcpd job would run the abandoned package. */
    public function deprecation(ConfigurationResult $config, string $installedJson): ?Deprecation
    {
        if (!$this->hasPhpcpdJob($config) || !$this->isInstalled($installedJson)) {
            return null;
        }

        return Deprecation::forAbandonedPhpcpd();
    }

    private function hasPhpcpdJob(ConfigurationResult $config): bool
    {
        foreach ($config->getJobs() as $job) {
            if ($job->getType() === 'phpcpd') {
                return true;
            }
        }
        return false;
    }

    /** Composer 2 wraps the list in `packages`; Composer 1 writes the list alone. */
    private function isInstalled(string $installedJson): bool
    {
        $content = is_file($installedJson) ? file_get_contents($installedJson) : false;
        $decoded = $content === false ? null : json_decode($content, true);
        if (!is_array($decoded)) {
            return false;
        }
        $packages = $decoded['packages'] ?? $decoded;

        return is_array($packages) && in_array(self::PACKAGE, array_column($packages, 'name'), true);
    }
}
