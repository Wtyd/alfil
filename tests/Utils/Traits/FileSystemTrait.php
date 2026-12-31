<?php

namespace Tests\Utils\Traits;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Utils\TestCase\SystemTestCase;
use Tests\Utils\TestsPath;

trait FileSystemTrait
{
    /**
     * @var string Path to directory for tests that require filesystem
     */
    protected $path = SystemTestCase::TESTS_PATH;

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Creates de directory structure for testing.
     * A root path, determinated by $path with two subdirectories, src and vendor.
     *
     * @param string $token
     * @return void
     */
    public function createDirStructure(string $token = ''): void
    {
        if (!empty($token)) {
        }
        mkdir("$this->path/$token/src", 0777, true);
        mkdir("$this->path/$token/vendor");
    }

    /**
     * Delete de directory structure for testing with all subdirectories and files.
     *
     * @param string $baseDir
     * @return void
     */
    public function deleteDirStructure(string $baseDir = ''): void
    {
        $baseDir = empty($baseDir) ? $this->path : $baseDir;

        if (is_dir($baseDir)) {
            self::deleteDir($baseDir);
        }
    }

    /**
     * The end of a test. Its folder goes, unless the test failed: then it is
     * what there is to look at, and it moves to `testsDir/failed/` under the
     * name of the test and of the folder it ran in. Not under Infection, whose
     * tests fail on purpose by the thousand.
     */
    public function deleteOrKeepDirStructure(): void
    {
        if (!$this->hasFailed() || getenv('INFECTION') !== false || !is_dir($this->path)) {
            $this->deleteDirStructure();
            return;
        }

        $kept = TestsPath::ofFailedTest(static::class, $this->getName(false), $this->dataName(), $this->path);
        $this->deleteDirStructure($kept);
        if (!is_dir(dirname($kept))) {
            // Another process may be making it right now: whoever loses finds it made.
            @mkdir(dirname($kept), 0777, true);
        }
        rename($this->path, $kept);
    }

    /**
     * Delete the directory and all its content. The tracked `.gitignore` of
     * `testsDir/` is one level above the folder of the tests: nothing here
     * has to be kept.
     *
     * @param string $dir
     * @return void
     */
    protected static function deleteDir(string $dir): void
    {
        $it = new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator(
            $it,
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
        rmdir($dir);
    }

    public static function cleanTestsFilesystem()
    {
        self::deleteDir(SystemTestCase::TESTS_PATH);
    }
}
