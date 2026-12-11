<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Hooks;

use Wtyd\Alfil\Hooks as GitHooks;

/**
 * Where the hook scripts of a project live. Since 4.1 that is `.alfil/hooks`;
 * until 4.0 it was `.githooks`, and an installation made there keeps being
 * used until it is moved — `alfil hook` runs unattended in every clone (it is
 * what Composer's post-install script calls), so it never relocates anything
 * by itself. Deprecated, to be removed in 5.0.
 *
 * One rule for every command (tests/Unit/Hooks/factors-githooks-entries.md):
 * `.alfil/hooks` when it exists; else `.githooks` when it holds a hook; else
 * `.alfil/hooks`. A `.githooks` that only holds the run history, or anything
 * else that is not a hook, is not an installation.
 */
final class HooksDirectory
{
    public const CURRENT = '.alfil/hooks';

    public const LEGACY = '.githooks';

    private string $rootPath;

    public function __construct(string $rootPath)
    {
        $this->rootPath = $rootPath;
    }

    /**
     * The directory hooks are installed in and read from, relative to the
     * root of the project: the value core.hooksPath is given.
     */
    public function inUse(): string
    {
        if (is_dir($this->path(self::CURRENT))) {
            return self::CURRENT;
        }

        return $this->hooksIn(self::LEGACY) === [] ? self::CURRENT : self::LEGACY;
    }

    public function isLegacy(): bool
    {
        return $this->inUse() === self::LEGACY;
    }

    /**
     * Whether `.githooks` still holds hooks while `.alfil/hooks` is the one
     * in use: they are never run again, and nothing else would say so.
     */
    public function hasLeftover(): bool
    {
        return $this->inUse() === self::CURRENT && $this->hooksIn(self::LEGACY) !== [];
    }

    /**
     * The hook scripts of one of the two directories: its regular files named
     * after a git event, sorted. Anything else in it is not a hook.
     *
     * @return string[]
     */
    public function hooksIn(string $directory): array
    {
        $path = $this->path($directory);
        if (!is_dir($path)) {
            return [];
        }

        $hooks = [];
        foreach (scandir($path) ?: [] as $entry) {
            if (GitHooks::validate($entry) && is_file($path . DIRECTORY_SEPARATOR . $entry)) {
                $hooks[] = $entry;
            }
        }

        return $hooks;
    }

    /**
     * What to tell the owner of an installation made before 4.1. Moving it is
     * two commands that already exist: `hook:clean` removes the scripts and
     * leaves the rest of `.githooks` alone, and `hook` then installs them in
     * `.alfil/hooks`.
     */
    public static function deprecationNotice(): string
    {
        return "'" . self::LEGACY . "' is deprecated and will no longer be used in 5.0: run 'alfil hook:clean' "
            . "and then 'alfil hook' to move the hooks to '" . self::CURRENT . "'.";
    }

    public static function leftoverNotice(): string
    {
        return "'" . self::LEGACY . "' still holds hook scripts that are no longer run: '" . self::CURRENT
            . "' takes precedence. Remove them.";
    }

    public function path(string $directory): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
    }
}
