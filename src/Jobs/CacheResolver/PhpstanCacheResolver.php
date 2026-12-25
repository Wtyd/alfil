<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Jobs\CacheResolver;

/**
 * Resolves the effective tmpDir for a PHPStan configuration.
 *
 * Walks the includes: chain recursively (cycle-safe). The current file's own
 * tmpDir wins over its includes; among siblings the last include in load
 * order wins. Expands the two placeholders that show up in real-world neon
 * configs:
 *   - %currentWorkingDirectory% — process cwd
 *   - %rootDir% — where PHPStan is installed: `vendor/phpstan/phpstan` of the
 *     working directory, when it is there
 *
 * A relative tmpDir is resolved from the directory of the .neon that declares
 * it, which is where PHPStan writes: `tmpDir: cache` in `qa/phpstan.neon` is
 * `qa/cache`, whatever the working directory.
 *
 * Other PHPStan placeholders (%env.X%, custom parameters, ...) are left
 * literal — the resolver is intentionally partial. If the resolved tmpDir
 * still contains an unexpanded placeholder, the caller is free to fall
 * back to the default.
 */
final class PhpstanCacheResolver
{
    /**
     * @return string|null Effective tmpDir with placeholders expanded, or null when no
     *                     tmpDir is declared in the include chain.
     */
    public static function resolve(string $configPath): ?string
    {
        $visited = [];
        return self::resolveRecursive($configPath, $visited);
    }

    /**
     * @param array<string, true> $visited
     */
    private static function resolveRecursive(string $configPath, array &$visited): ?string
    {
        if (!is_file($configPath) || !is_readable($configPath)) {
            return null;
        }
        $real = realpath($configPath);
        if ($real === false || isset($visited[$real])) {
            return null;
        }
        $visited[$real] = true;

        $content = file_get_contents($real);
        if ($content === false) {
            return null;
        }

        $tmpDir = null;

        foreach (self::extractIncludes($content) as $include) {
            $resolvedInclude = self::resolveIncludePath($real, $include);
            $childTmp = self::resolveRecursive($resolvedInclude, $visited);
            if ($childTmp !== null) {
                $tmpDir = $childTmp;
            }
        }

        $own = self::extractTmpDir($content);
        if ($own !== null) {
            $tmpDir = self::fromItsConfig($own, $real);
        }

        return $tmpDir;
    }

    /**
     * PHPStan takes a relative tmpDir from the directory of the .neon that
     * declares it, as it does with an include. One that still has a
     * placeholder is not a path yet: the caller says so.
     */
    private static function fromItsConfig(string $declared, string $configPath): string
    {
        $tmpDir = self::expandPlaceholders($declared);

        return strpos($tmpDir, '%') === false ? self::resolveIncludePath($configPath, $tmpDir) : $tmpDir;
    }

    /**
     * @return string[]
     */
    private static function extractIncludes(string $content): array
    {
        $lines = preg_split('/\R/', $content) ?: [];
        $inIncludes = false;
        $includes = [];
        foreach ($lines as $line) {
            if (preg_match('/^includes:\s*$/', $line)) {
                $inIncludes = true;
                continue;
            }
            if (!$inIncludes) {
                continue;
            }
            if (preg_match('/^\s+-\s+(.+?)(?:\s*#.*)?$/', $line, $matches)) {
                $value = trim($matches[1], "\"'");
                if ($value !== '') {
                    $includes[] = $value;
                }
                continue;
            }
            $trimmed = ltrim($line);
            if ($trimmed === '' || $trimmed[0] === '#') {
                continue;
            }
            $inIncludes = false;
        }
        return $includes;
    }

    /**
     * tmpDir is read only when nested directly under a top-level "parameters:" block.
     * NEON otherwise allows "tmpDir" as an arbitrary key inside services or other
     * sections — without context tracking we'd misread those as PHPStan's tmpDir.
     */
    private static function extractTmpDir(string $content): ?string
    {
        $lines = preg_split('/\R/', $content) ?: [];
        $tmpDir = null;
        $insideParameters = false;

        foreach ($lines as $line) {
            if (self::isBlankOrComment($line)) {
                continue;
            }
            if (self::isTopLevelKey($line)) {
                $insideParameters = preg_match('/^parameters:\s*$/', $line) === 1;
                continue;
            }
            if ($insideParameters && preg_match('/^\s+tmpDir:\s*([^#\s].*?)\s*(?:#.*)?$/', $line, $matches)) {
                $tmpDir = trim($matches[1], "\"'");
            }
        }
        return $tmpDir;
    }

    private static function isBlankOrComment(string $line): bool
    {
        $trimmed = ltrim($line);
        return $trimmed === '' || $trimmed[0] === '#';
    }

    private static function isTopLevelKey(string $line): bool
    {
        return $line !== '' && !ctype_space($line[0]) && $line[0] !== "\t";
    }

    private static function resolveIncludePath(string $parentPath, string $include): string
    {
        if ($include === '') {
            return $include;
        }
        if ($include[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $include)) {
            return $include;
        }
        return dirname($parentPath) . DIRECTORY_SEPARATOR . $include;
    }

    /**
     * `%rootDir%` is where PHPStan is installed, not where the .neon is. When
     * it is not in `vendor/` of the working directory (a global install) the
     * placeholder stays, and the caller says the cache is elsewhere.
     */
    private static function expandPlaceholders(string $value): string
    {
        $cwd = getcwd();
        $cwd = $cwd !== false ? $cwd : '.';
        $placeholders = ['%currentWorkingDirectory%' => $cwd];
        if (is_dir("$cwd/vendor/phpstan/phpstan")) {
            $placeholders['%rootDir%'] = "$cwd/vendor/phpstan/phpstan";
        }

        return strtr($value, $placeholders);
    }
}
