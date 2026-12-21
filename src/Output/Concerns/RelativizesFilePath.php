<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\Concerns;

use Wtyd\Alfil\Utils\Platform;

/**
 * Converts absolute file paths within the current working directory to relative paths.
 *
 * Structured output formats (Code Climate, SARIF) expect paths relative to the
 * workspace root. Tool parsers sometimes emit absolute paths (phpcs, for example);
 * this trait normalises them. Paths outside the CWD and already-relative paths are
 * left untouched.
 */
trait RelativizesFilePath
{
    private function relativizePath(string $path): string
    {
        // Windows names the same file with either separator, and a tool may
        // print one while PHP gives the working directory with the other. The
        // reports want `/` whatever the path turns out to be.
        if (Platform::isWindows()) {
            $path = str_replace('\\', '/', $path);
        }
        $cwd = getcwd();
        if ($cwd === false || !Platform::isAbsolutePath($path)) {
            return $path;
        }
        if (Platform::isWindows()) {
            $cwd = str_replace('\\', '/', $cwd);
        }
        $prefix = rtrim($cwd, '/') . '/';
        // Windows does not tell `c:\` from `C:\`, nor `Src` from `src`.
        $inside = Platform::isWindows() ? stripos($path, $prefix) === 0 : strpos($path, $prefix) === 0;
        if ($inside) {
            return substr($path, strlen($prefix));
        }
        return $path;
    }
}
