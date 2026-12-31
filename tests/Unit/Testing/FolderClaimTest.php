<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Utils\TestsPath;
use Tests\Utils\Traits\FileSystemTrait;

/**
 * One folder, one process at a time. See factors.md.
 *
 * The other process is a real one (tests/Support/hold-folder.php): a lock is
 * between processes, and inside this one nothing can stand in for it.
 *
 * @requires OS Linux|Darwin
 */
class FolderClaimTest extends UnitTestCase
{
    use FileSystemTrait;

    private const PROJECT = __DIR__ . '/../../..';

    private string $sandbox;

    /** @var string The file the processes started here wait for before they end. */
    private string $release;

    /** @var string[] The file each of those processes creates on its way out. */
    private array $done = [];

    /** @var string[] What the last test leaves in `testsDir/`, relative to the project. */
    private array $leftInTheProject = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = sys_get_temp_dir() . '/alfil-claim-' . uniqid('', true);
        mkdir($this->sandbox);
        $this->release = $this->sandbox . '/release';
    }

    protected function tearDown(): void
    {
        touch($this->release);
        // The sandbox goes once whoever waits for that file has seen it.
        $this->waitUntil(function (): bool {
            clearstatcache();
            return array_filter($this->done, 'is_file') === $this->done;
        });
        self::deleteDir($this->sandbox);

        foreach ($this->leftInTheProject as $path) {
            $path = self::PROJECT . '/' . $path;
            is_dir($path) ? self::deleteDir($path) : @unlink($path);
        }

        parent::tearDown();
    }

    /** @test */
    public function a_free_folder_is_taken_with_a_lock_next_to_it_and_stays_with_the_process(): void
    {
        $this->assertTrue(TestsPath::claim($this->sandbox . '/work'));
        $this->assertSame(['.', '..', '.work.lock'], scandir($this->sandbox));

        $this->assertTrue(TestsPath::claim($this->sandbox . '/work'), 'It already has it.');
    }

    /** @test */
    public function a_folder_another_process_has_is_refused_until_that_process_ends(): void
    {
        $this->startHolder($this->sandbox . '/held', false);

        $this->assertFalse(TestsPath::claim($this->sandbox . '/held'));
        $this->assertTrue(TestsPath::claim($this->sandbox . '/another'), 'Each folder has its own lock.');

        touch($this->release);

        $this->assertTrue($this->waitUntil(function (): bool {
            return TestsPath::claim($this->sandbox . '/held');
        }));
    }

    /**
     * @test
     *
     * A process started by a test and left running inherits what its parent
     * had open. With the lock among it, the folder would stay taken after the
     * tests have ended, and the next run would be told to wait for nobody.
     */
    public function a_process_left_behind_does_not_keep_the_folder(): void
    {
        $this->startHolder($this->sandbox . '/held', true);

        $this->assertTrue(TestsPath::claim($this->sandbox . '/held'));
        $this->assertFileDoesNotExist($this->done[0], 'The process left behind is still there.');
    }

    /**
     * @test
     * @dataProvider foldersOfTheProcess
     *
     * The folder is deleted before and after every test. A process that finds
     * it taken stops there: a test that went on would delete the files of the
     * tests of the other.
     *
     * @param string[]|null $left What is in the folder afterwards; null, no folder.
     */
    public function a_process_stops_before_touching_a_folder_that_is_taken(
        bool $taken,
        bool $fromElsewhere,
        int $exitCode,
        string $said,
        ?array $left
    ): void {
        $folder = 'testsDir/claim-' . uniqid();
        $this->leftInTheProject = [$folder, 'testsDir/.' . basename($folder) . '.lock'];
        mkdir(self::PROJECT . '/' . $folder);
        touch(self::PROJECT . '/' . $folder . '/of-the-other-process');
        if ($taken) {
            $this->assertTrue(TestsPath::claim(self::PROJECT . '/' . $folder));
        }

        $process = proc_open(
            [PHP_BINARY, self::PROJECT . '/tests/Support/test-in-folder.php', $folder, 'passes'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $fromElsewhere ? $this->sandbox : self::PROJECT
        );
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(
            [$exitCode, str_replace('{folder}', $folder, $said), $left],
            [proc_close($process), $stderr, is_dir(self::PROJECT . '/' . $folder) ? scandir(self::PROJECT . '/' . $folder) : null]
        );
    }

    /** @return array<string, array{bool, bool, int, string, ?string[]}> taken, run from another directory, exit code, stderr, what is left */
    public function foldersOfTheProcess(): array
    {
        $told = "\nAnother PHPUnit process is working in {folder}, and each one deletes its folder before and after every test.\n"
            . "Wait for it to end, or give this one a folder of its own: TEST_TOKEN=2 vendor/bin/phpunit ...\n";

        return [
            'taken by another process'              => [true, false, 1, $told, ['.', '..', 'of-the-other-process']],
            // The lock is the one of the project, wherever a test has moved the process to.
            'taken, and this one is somewhere else' => [true, true, 1, $told, ['.', '..', 'of-the-other-process']],
            'free'                                  => [false, false, 0, '', null],
        ];
    }

    /**
     * Another process takes the folder: this returns once it has it.
     *
     * @param bool $leavesAChild It ends at once, and a process of its own stays behind.
     */
    private function startHolder(string $folder, bool $leavesAChild): void
    {
        $ready = $this->sandbox . '/ready';
        $this->done[] = $done = $this->sandbox . '/done-' . count($this->done);

        exec(sprintf(
            '%s %s %s %s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::PROJECT . '/tests/Support/hold-folder.php'),
            escapeshellarg($folder),
            escapeshellarg($ready),
            escapeshellarg($this->release),
            escapeshellarg($done),
            $leavesAChild ? 'child' : '> /dev/null 2>&1 &'
        ));

        $this->assertTrue($this->waitUntil(static function () use ($ready): bool {
            clearstatcache();
            return is_file($ready);
        }), 'The other process never took the folder.');
    }

    /** Waits for a fact, five seconds at most. */
    private function waitUntil(callable $happened): bool
    {
        for ($i = 0; $i < 500; $i++) {
            if ($happened()) {
                return true;
            }
            usleep(10000);
        }

        return false;
    }
}
