<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Utils\Traits\ProjectWithCachesTrait;

/**
 * `cache:clear` deletes a cache directory whole, so it does not touch one that
 * is, or contains, the project or a path of a job.
 *
 * Factor table: factors-cache-clear.md.
 */
class CacheClearProtectedPathsTest extends TestCase
{
    use ProjectWithCachesTrait;

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider notCaches
     */
    public function it_does_not_delete_what_cannot_be_a_cache(string $cacheDir, string $what): void
    {
        $alfil = getcwd() . '/alfil';
        $this->projectWithCacheIn($cacheDir);
        $files = $this->filesLeft();

        $process = $this->clear($alfil, []);

        $this->assertSame(
            "  \u{2717} rector: $cacheDir not deleted: it is, or contains, $what. Give the tool a cache directory of its own.\n"
            . "  \u{2714} phpcs: deleted .phpcs.cache\n"
            . "\nCache clear complete: 1 item(s) deleted.\n",
            $this->withoutColors($process->getOutput()),
            $process->getErrorOutput()
        );
        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(array_values(array_diff($files, ['project/.phpcs.cache'])), $this->filesLeft());
    }

    public function notCaches(): array
    {
        $src = "src, a path of the job 'rector'";

        return [
            'the project'                        => ['.', 'the project'],
            'the project, by its name'           => ['../project', 'the project'],
            'its parent'                         => ['..', 'the project'],
            'a path of the job'                  => ['src', $src],
            'a path, written in another way'     => ['./lib/../src/', $src],
            'a link to a path'                   => ['link-to-src', $src],
            'a path of another job'              => ['lib', "lib, a path of the job 'phpcs'"],
            'the parent of a path'               => ['app', "app/code, a path of the job 'phpcs'"],
        ];
    }

    /** @test */
    public function the_paths_of_a_job_that_was_not_asked_for_are_not_deleted_either(): void
    {
        $alfil = getcwd() . '/alfil';
        $this->projectWithCacheIn('lib');
        $files = $this->filesLeft();

        $process = $this->clear($alfil, ['rector']);

        $this->assertSame(1, $process->getExitCode(), $process->getOutput());
        $this->assertSame($files, $this->filesLeft());
    }

    /** @test It is only a warning in the configuration, and the job runs with it. */
    public function paths_written_as_a_string_are_not_deleted_either(): void
    {
        $alfil = getcwd() . '/alfil';
        $this->projectWithCacheIn('src', ['paths' => 'src']);
        $files = $this->filesLeft();

        $process = $this->clear($alfil, ['rector']);

        $this->assertStringContainsString('src not deleted', $process->getOutput());
        $this->assertSame(1, $process->getExitCode(), $process->getOutput());
        $this->assertSame($files, $this->filesLeft());
    }

    /** @test For realpath() it is the working directory. */
    public function an_empty_path_is_not_taken_for_the_project(): void
    {
        $alfil = getcwd() . '/alfil';
        $this->projectWithCacheIn('', ['type' => 'phpmd', 'rules' => 'unusedcode', 'cache-file' => '']);

        $process = $this->clear($alfil, ['rector']);

        $this->assertStringContainsString('(not found)', $process->getOutput());
        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
    }

    /**
     * @test
     * @dataProvider caches
     */
    public function it_deletes_any_other_directory(string $cacheDir, array $deleted): void
    {
        $alfil = getcwd() . '/alfil';
        $this->projectWithCacheIn($cacheDir);
        $files = $this->filesLeft();

        $process = $this->clear($alfil, ['rector']);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
        $this->assertSame(array_values(array_diff($files, $deleted)), $this->filesLeft());
    }

    public function caches(): array
    {
        return [
            'inside a path'                    => ['src/.cache', ['project/src/.cache/x']],
            'its name starts like a path'      => ['src-cache', ['project/src-cache/x']],
            'outside the project'              => ['../volume', ['volume/x']],
            'does not exist'                   => ['nothing-here', []],
        ];
    }

    /** @param string[] $names */
    private function clear(string $alfil, array $names): Process
    {
        $process = new Process(array_merge([PHP_BINARY, $alfil, 'cache:clear'], $names));
        $process->run();
        return $process;
    }

    private function withoutColors(string $output): string
    {
        return (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
    }
}
