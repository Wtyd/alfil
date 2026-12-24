<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

class CacheClearCommandTest extends SystemTestCase
{
    private string $configPath;

    /** @var string[] Cache files/dirs created during tests, cleaned up in tearDown */
    private array $cacheArtifacts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_src', 'phpmd_src']]])
            ->setV3Jobs([
                'phpcs_src' => ['type' => 'phpcs', 'paths' => [self::TESTS_PATH . '/src'], 'standard' => 'PSR12'],
                'phpmd_src' => ['type' => 'phpmd', 'paths' => [self::TESTS_PATH . '/src'], 'rules' => 'unusedcode'],
            ])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        foreach ($this->cacheArtifacts as $path) {
            if (is_dir($path)) {
                $this->deleteDirStructure($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /** @test */
    public function it_exits_0_when_no_caches_exist()
    {
        $this->artisan("cache:clear --config=$this->configPath")
            ->assertExitCode(0);
    }

    /** @test */
    public function it_clears_cache_for_a_specific_job()
    {
        $this->createCacheFile('.phpcs.cache');

        $this->artisan("cache:clear phpcs_src --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist('.phpcs.cache');
    }

    /** @test */
    public function it_does_not_clear_other_jobs_when_specific_job_given()
    {
        $this->createCacheFile('.phpcs.cache');
        $this->createCacheFile('.phpmd.result-cache.php');

        $this->artisan("cache:clear phpcs_src --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist('.phpcs.cache');
        $this->assertFileExists('.phpmd.result-cache.php');
    }

    /** @test */
    public function it_clears_caches_for_all_jobs_in_a_flow()
    {
        $this->createCacheFile('.phpcs.cache');
        $this->createCacheFile('.phpmd.result-cache.php');

        $this->artisan("cache:clear qa --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist('.phpcs.cache');
        $this->assertFileDoesNotExist('.phpmd.result-cache.php');
    }

    /** @test */
    public function it_returns_exit_1_for_unknown_name()
    {
        $this->artisan("cache:clear inventado --config=$this->configPath")
            ->assertExitCode(1);
    }

    /** @test */
    public function it_clears_valid_jobs_and_returns_exit_1_when_mixed_with_unknown()
    {
        $this->createCacheFile('.phpcs.cache');

        $this->artisan("cache:clear phpcs_src inventado --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertFileDoesNotExist('.phpcs.cache');
    }

    /** @test */
    public function it_clears_all_jobs_when_no_arguments_given()
    {
        $this->createCacheFile('.phpcs.cache');
        $this->createCacheFile('.phpmd.result-cache.php');

        $this->artisan("cache:clear --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist('.phpcs.cache');
        $this->assertFileDoesNotExist('.phpmd.result-cache.php');
    }

    /** @test The message goes to stderr (BUG-5), which the harness does not capture; the exit code is the contract. */
    public function it_rejects_a_v2_configuration()
    {
        file_put_contents($this->configPath, "<?php return ['Options' => ['execution' => 'full'], 'Tools' => ['phpstan']];");

        $this->artisan("cache:clear --config=$this->configPath")
            ->assertExitCode(1);
    }

    /** @test */
    public function it_surfaces_resolution_warning_when_rector_config_is_unparseable()
    {
        $rectorConfig = self::TESTS_PATH . '/rector.php';
        file_put_contents(
            $rectorConfig,
            "<?php\nreturn function (\$config) { \$config->cacheDirectory(\$dynamicCacheDir); };\n"
        );
        $this->cacheArtifacts[] = $rectorConfig;

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['rector_src']]])
            ->setV3Jobs([
                'rector_src' => [
                    'type'   => 'rector',
                    'paths'  => [self::TESTS_PATH . '/src'],
                    'config' => $rectorConfig,
                ],
            ])
            ->buildInFileSystem();

        $exitCode = \Illuminate\Support\Facades\Artisan::call("cache:clear rector_src --config=$this->configPath");
        $output = \Illuminate\Support\Facades\Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('could not parse cacheDirectory', $output);
        $this->assertStringContainsString("declare 'cache-dir'", $output);
    }

    /** @test */
    public function it_clears_cache_directory()
    {
        $cacheDir = '.psalm/cache';
        $this->createCacheDir($cacheDir, ['results.cache', 'data.bin']);

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['psalm_src']]])
            ->setV3Jobs([
                'psalm_src' => ['type' => 'psalm', 'paths' => [self::TESTS_PATH . '/src']],
            ])
            ->buildInFileSystem();

        $this->artisan("cache:clear --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertDirectoryDoesNotExist($cacheDir);
    }

    public function phpstanTmpDirProvider(): array
    {
        $phpstanOwn = ['resultCache.php', 'cache/nette.configurator/Container_x.php', 'cache/PHPStan/a/b.php'];
        $foreign = ['.gitkeep', '.phpcs.result.cache', 'rector/x', 'resultCache.php.bak'];

        return [
            'dedicated to phpstan'       => [$phpstanOwn, []],
            'shared with other tools'    => [$phpstanOwn, $foreign],
            'only foreign files'         => [[], $foreign],
            'does not exist'             => [null, []],
        ];
    }

    /**
     * @test
     * @dataProvider phpstanTmpDirProvider
     * BUG-49: tmpDir is PHPStan's working directory, often shared (`qa/cache`).
     * Only what PHPStan writes there goes: its result cache and its `cache/`.
     *
     * @param string[]|null $phpstanFiles null: the tmpDir does not exist
     * @param string[] $foreignFiles
     */
    public function phpstan_clears_only_its_own_files_in_tmp_dir(?array $phpstanFiles, array $foreignFiles)
    {
        $tmpDir = getcwd() . '/' . self::TESTS_PATH . '/qa/cache';
        $this->cacheArtifacts[] = getcwd() . '/' . self::TESTS_PATH . '/qa';
        if ($phpstanFiles !== null) {
            foreach (array_merge($phpstanFiles, $foreignFiles) as $file) {
                @mkdir(dirname("$tmpDir/$file"), 0755, true);
                file_put_contents("$tmpDir/$file", 'x');
            }
            @mkdir($tmpDir, 0755, true);
        }
        $neon = self::TESTS_PATH . '/phpstan.neon';
        file_put_contents($neon, "parameters:\n    level: 0\n    tmpDir: $tmpDir\n");
        $this->cacheArtifacts[] = $neon;

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'phpstan', 'config' => $neon, 'paths' => [self::TESTS_PATH . '/src']],
            ])
            ->buildInFileSystem();

        $this->artisan("cache:clear phpstan_src --config=$this->configPath")
            ->assertExitCode(0);

        if ($phpstanFiles === null) {
            $this->assertDirectoryDoesNotExist($tmpDir, 'cache:clear must not create the tmpDir');
            return;
        }
        $this->assertDirectoryExists($tmpDir);
        $this->assertFileDoesNotExist("$tmpDir/resultCache.php");
        $this->assertDirectoryDoesNotExist("$tmpDir/cache");
        foreach ($foreignFiles as $file) {
            $this->assertFileExists("$tmpDir/$file");
        }
    }

    /**
     * A cache directory with links in it, or that is a link itself. Factor table:
     *   - the directory: a real one / a link to another directory (a cache kept on another volume)
     *   - an entry in it: file / subdirectory / link to a file outside / link to a directory outside / broken link
     * Invariant: a link is removed and never followed, so nothing outside the cache is deleted; a
     * directory that is a link is emptied and stays; the command ends with exit 0, not an exception.
     */
    public function cacheDirectoryWithLinksProvider(): array
    {
        $rows = [];
        foreach (['a real directory' => false, 'a link to another directory' => true] as $directory => $linked) {
            foreach (['file', 'subdirectory', 'link to a file outside', 'link to a directory outside', 'broken link'] as $entry) {
                $rows["$directory with a $entry"] = [$linked, $entry];
            }
        }

        return $rows;
    }

    /**
     * @test
     * @dataProvider cacheDirectoryWithLinksProvider
     */
    public function it_never_deletes_what_a_link_in_the_cache_directory_points_to(bool $linked, string $entry)
    {
        $outside = sys_get_temp_dir() . '/alfil-cache-links-' . bin2hex(random_bytes(6));
        mkdir("$outside/kept-dir", 0755, true);
        mkdir("$outside/volume");
        file_put_contents("$outside/kept.txt", 'kept');
        file_put_contents("$outside/kept-dir/inside.txt", 'kept');
        mkdir('.psalm');
        $cacheDir = '.psalm/cache';
        $linked ? symlink("$outside/volume", $cacheDir) : mkdir($cacheDir);
        $entries = [
            'file'                        => function (string $path): void {
                file_put_contents($path, 'x');
            },
            'subdirectory'                => function (string $path): void {
                mkdir($path);
                file_put_contents("$path/nested.cache", 'x');
            },
            'link to a file outside'      => function (string $path) use ($outside): void {
                symlink("$outside/kept.txt", $path);
            },
            'link to a directory outside' => function (string $path) use ($outside): void {
                symlink("$outside/kept-dir", $path);
            },
            'broken link'                 => function (string $path) use ($outside): void {
                symlink("$outside/gone", $path);
            },
        ];
        // The entry under test between two files: whatever it does, the rest is still cleared.
        file_put_contents("$cacheDir/a.cache", 'x');
        $entries[$entry]("$cacheDir/m-entry");
        file_put_contents("$cacheDir/z.cache", 'x');

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['psalm_src']]])
            ->setV3Jobs(['psalm_src' => ['type' => 'psalm', 'paths' => [self::TESTS_PATH . '/src']]])
            ->buildInFileSystem();

        try {
            $this->artisan("cache:clear --config=$this->configPath")
                ->assertExitCode(0);

            $this->assertSame(
                ['kept', 'kept'],
                [@file_get_contents("$outside/kept.txt"), @file_get_contents("$outside/kept-dir/inside.txt")],
                'What a link points to is outside the cache'
            );
            if ($linked) {
                $this->assertTrue(is_link($cacheDir), 'The link to the cache volume stays');
                $this->assertSame(['.', '..'], scandir("$outside/volume"), 'The cache volume is emptied');
            } else {
                $this->assertFalse(file_exists($cacheDir) || is_link($cacheDir), 'The cache directory is deleted');
            }
        } finally {
            // rm does not follow links, which the helpers of the suite do.
            shell_exec('rm -rf .psalm ' . escapeshellarg($outside));
        }
    }

    private function createCacheFile(string $path): void
    {
        file_put_contents($path, 'fake');
        $this->cacheArtifacts[] = $path;
    }

    private function createCacheDir(string $dir, array $files = []): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        foreach ($files as $file) {
            file_put_contents("$dir/$file", 'fake');
        }
        $topLevel = explode('/', $dir)[0];
        $this->cacheArtifacts[] = $topLevel;
    }
}
