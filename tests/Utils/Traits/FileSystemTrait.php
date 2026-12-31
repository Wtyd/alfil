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
     * @param string $subdirectory Of $path, to make the structure in it instead.
     * @return void
     */
    public function createDirStructure(string $subdirectory = ''): void
    {
        mkdir("$this->path/$subdirectory/src", 0777, true);
        mkdir("$this->path/$subdirectory/vendor");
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

        $this->claimTheFolderOfTheProcess($baseDir);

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

    /**
     * The folder of the process is deleted before and after every test, so
     * before touching it the process takes it. If another one has it (the same
     * group launched twice without TEST_TOKEN), going on would delete that
     * one's files under its feet: this one stops and says how to get a folder
     * of its own. The lock is always the one of the project, wherever the test
     * has moved to.
     */
    private function claimTheFolderOfTheProcess(string $dir): void
    {
        if ($dir !== SystemTestCase::TESTS_PATH || TestsPath::claim(dirname(__DIR__, 3) . '/' . $dir)) {
            return;
        }

        fwrite(STDERR, sprintf(TestsPath::TAKEN, $dir));
        exit(1);
    }
}
