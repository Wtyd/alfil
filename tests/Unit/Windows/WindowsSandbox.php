<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

/**
 * A directory of its own for each test, under the canonical temp directory
 * (the runner gives it under its short 8.3 name, which is another spelling of
 * the same path).
 */
trait WindowsSandbox
{
    private string $sandbox = '';

    private function makeSandbox(string $name): string
    {
        $this->sandbox = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . $name . '-' . uniqid('', true);
        mkdir($this->sandbox, 0777, true);

        return $this->sandbox;
    }

    private function removeSandbox(): void
    {
        if ($this->sandbox !== '' && is_dir($this->sandbox)) {
            $this->removeTree($this->sandbox);
        }
    }

    private function removeTree(string $dir): void
    {
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $item) {
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
                continue;
            }
            // Git writes its objects read-only, and Windows refuses to delete those.
            chmod($path, 0666);
            $this->removeLink($path);
        }
        rmdir($dir);
    }

    /** Writes a file of the sandbox, creating its directories, and returns its path. */
    private function write(string $relative, string $content): string
    {
        $path = $this->sandbox . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);

        return $path;
    }
}
