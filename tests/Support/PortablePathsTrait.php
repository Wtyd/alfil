<?php

declare(strict_types=1);

namespace Tests\Support;

use Wtyd\Alfil\Utils\Platform;

/**
 * For tests that compare paths or output, or clean up links, on POSIX and on Windows.
 */
trait PortablePathsTrait
{
    /**
     * The path, or each path of a list, with `/` as the only separator.
     * Windows accepts both and mixes them: PHP joins with `\`, a test with `/`.
     *
     * @param string|string[] $paths
     * @return string|string[]
     */
    protected function slashed($paths)
    {
        return str_replace('\\', '/', $paths);
    }

    /**
     * @param string|string[] $expected
     * @param string|string[] $actual
     */
    protected function assertSamePath($expected, $actual, string $message = ''): void
    {
        $this->assertSame($this->slashed($expected), $this->slashed($actual), $message);
    }

    /** The text with `\n` line endings: Symfony's output ends its lines with PHP_EOL. */
    protected function lf(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }

    /** Windows removes a link to a directory with rmdir(): unlink() refuses it. */
    protected function removeLink(string $link): void
    {
        Platform::isWindows() && is_dir($link) ? rmdir($link) : unlink($link);
    }
}
