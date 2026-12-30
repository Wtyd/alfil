<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

use Tests\Utils\ConfigurationFileBuilder;

/**
 * A project to run `cache:clear` in with a cache directory that may not be one.
 * It is a directory of the sandbox, not the sandbox itself: what `..` deletes
 * is in there too.
 */
trait ProjectWithCachesTrait
{
    use GitSandboxTrait;

    /**
     * The job `rector` has the cache directory of the test and checks `src`; `phpcs` checks
     * `lib` and `app/code`, and its cache is a file of its own.
     *
     * @param array $rector what the job `rector` has different
     */
    protected function projectWithCacheIn(string $cacheDir, array $rector = []): void
    {
        $this->setUpGitSandbox();
        $files = ['src/A.php', 'src/.cache/x', 'src-cache/x', 'lib/B.php', 'app/code/C.php', '.phpcs.cache', '../volume/x'];
        mkdir('project');
        chdir('project');
        foreach ($files as $file) {
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, 'x');
        }
        symlink('src', 'link-to-src');
        file_put_contents('alfil.php', (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->addV3Flow('qa', ['rector', 'phpcs'])
            ->addV3Job('rector', $rector['type'] ?? 'rector', $rector + ['paths' => ['src'], 'cache-dir' => $cacheDir])
            ->addV3Job('phpcs', 'phpcs', ['paths' => ['lib', 'app/code'], 'standard' => 'PSR12'])
            ->buildPhp());
    }

    /** @return string[] the files left of the project and next to it, sorted; without those of git */
    protected function filesLeft(): array
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator((string) $this->sandboxDir, \FilesystemIterator::SKIP_DOTS)
        );
        $files = [];
        foreach ($items as $item) {
            $file = substr($item->getPathname(), strlen((string) $this->sandboxDir) + 1);
            if ($item->isFile() && strpos($file, '.git/') !== 0) {
                $files[] = $file;
            }
        }
        sort($files);
        return $files;
    }
}
