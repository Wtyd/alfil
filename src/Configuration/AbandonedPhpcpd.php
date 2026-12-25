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
        $vendorBinary = dirname($installedJson, 2) . '/bin/phpcpd';
        if (!$this->aJobRunsThePackage($config, $vendorBinary) || !$this->isInstalled($installedJson)) {
            return null;
        }

        return Deprecation::forAbandonedPhpcpd();
    }

    /**
     * A phpcpd job runs the package in `vendor/` when it takes
     * `vendor/bin/phpcpd`: by default, or because its executable-path names
     * it. One pointed at another binary runs something else.
     */
    private function aJobRunsThePackage(ConfigurationResult $config, string $vendorBinary): bool
    {
        $ofThePackage = ['', 'vendor/bin/phpcpd', './vendor/bin/phpcpd', $vendorBinary];
        foreach ($config->getJobs() as $job) {
            $executable = $job->getConfig()['executable-path'] ?? '';
            if ($job->getType() === 'phpcpd' && in_array($executable, $ofThePackage, true)) {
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
