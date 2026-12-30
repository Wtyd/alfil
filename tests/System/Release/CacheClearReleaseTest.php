<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\ProjectWithCachesTrait;

/**
 * @group release
 */
class CacheClearReleaseTest extends ReleaseTestCase
{
    use ProjectWithCachesTrait;

    private string $configPath;

    /** @var string[] Extra files/dirs created in tests, cleaned in tearDown. */
    private array $artifacts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';

        $this->configurationFileBuilder->enableV3Mode();

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_src']]])
            ->setV3Jobs([
                'phpcs_src' => ['type' => 'phpcs', 'paths' => [self::TESTS_PATH . '/src'], 'standard' => 'PSR12'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        foreach ($this->artifacts as $path) {
            $this->removeArtifact($path);
        }
        $this->artifacts = [];
        parent::tearDown();
    }

    /** @test */
    public function it_clears_caches_reporting_not_found()
    {
        @unlink('.phpcs.cache');

        passthru("$this->alfil cache:clear --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('not found', $this->getActualOutput());
    }

    /** @test */
    public function it_clears_specific_job_cache()
    {
        file_put_contents('.phpcs.cache', 'fake cache');

        passthru("$this->alfil cache:clear phpcs_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('deleted', $this->getActualOutput());
        $this->assertFileDoesNotExist('.phpcs.cache');
    }

    /**
     * Up to 4.1 it deleted the project, with its `.git`, or the code of a job.
     *
     * @test
     * @dataProvider directoriesThatAreNotCaches
     */
    public function it_does_not_delete_the_project_nor_the_code_of_a_job(string $cacheDir)
    {
        $alfil = escapeshellarg((string) realpath($this->alfil));
        $this->projectWithCacheIn($cacheDir);
        $files = $this->filesLeft();

        exec("$alfil cache:clear rector 2>&1", $output, $exitCode);

        $this->assertSame($files, $this->filesLeft(), implode("\n", $output));
        $this->assertSame(1, $exitCode, implode("\n", $output));
        $this->assertStringContainsString("$cacheDir not deleted", implode("\n", $output));
    }

    public function directoriesThatAreNotCaches(): array
    {
        return ['the project' => ['.'], 'its parent' => ['..'], 'the code' => ['src'], 'the code of another job' => ['lib']];
    }

    /**
     * @test
     * Bug origen del usuario: tmpDir vivo en una cadena de includes y
     * referenciado con %currentWorkingDirectory%. Antes del fix, cache:clear
     * caía a /tmp/phpstan (default) y nunca borraba la caché real.
     */
    public function release_phpstan_resolves_tmpdir_through_includes_with_placeholder()
    {
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-ci.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $this->writeArtifact(self::TESTS_PATH . '/phpstan-base.neon', "parameters:\n    tmpDir: %currentWorkingDirectory%/qa-cache\n");
        $this->writeArtifact(self::TESTS_PATH . '/phpstan-ci.neon', "includes:\n    - phpstan-base.neon\n");

        $cacheDir = getcwd() . '/qa-cache';
        $this->mkArtifactDir($cacheDir);
        file_put_contents("$cacheDir/resultCache.php", 'fake');

        passthru("$this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist("$cacheDir/resultCache.php");
    }

    /**
     * @test
     * BUG-49: tmpDir es el directorio de trabajo de PHPStan y suele estar
     * compartido (`qa/cache`). Hasta 4.1 cache:clear lo borraba entero, con
     * las cachés de otras herramientas y un .gitkeep versionado dentro.
     */
    public function release_phpstan_clears_only_its_own_files_in_a_shared_tmp_dir()
    {
        $cacheDir = getcwd() . '/qa-shared-cache';
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-shared.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);
        $this->writeArtifact(self::TESTS_PATH . '/phpstan-shared.neon', "parameters:\n    tmpDir: $cacheDir\n");
        $this->mkArtifactDir($cacheDir);
        mkdir("$cacheDir/cache/nette.configurator", 0755, true);
        mkdir("$cacheDir/rector");
        foreach (['resultCache.php', 'cache/nette.configurator/Container.php', '.gitkeep', '.phpcs.result.cache', 'rector/x'] as $file) {
            file_put_contents("$cacheDir/$file", 'fake');
        }

        passthru("$this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist("$cacheDir/resultCache.php");
        $this->assertDirectoryDoesNotExist("$cacheDir/cache");
        $this->assertFileExists("$cacheDir/.gitkeep");
        $this->assertFileExists("$cacheDir/.phpcs.result.cache");
        $this->assertFileExists("$cacheDir/rector/x");
    }

    /**
     * @test
     * `tmpDir: cache` in `qa/phpstan.neon` is `qa/cache`: PHPStan takes a
     * relative tmpDir from the directory of the .neon. cache:clear looked for
     * it in the working directory, reported `not found` and deleted nothing.
     */
    public function release_phpstan_takes_a_relative_tmpdir_from_the_directory_of_its_neon()
    {
        $this->mkArtifactDir(self::TESTS_PATH . '/qa/cache/cache');
        $this->artifacts[] = self::TESTS_PATH . '/qa';
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/qa/phpstan.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);
        file_put_contents(self::TESTS_PATH . '/qa/phpstan.neon', "parameters:\n    tmpDir: cache\n");
        file_put_contents(self::TESTS_PATH . '/qa/cache/resultCache.php', 'fake');

        passthru("$this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/qa/cache/resultCache.php');
        $this->assertDirectoryDoesNotExist(self::TESTS_PATH . '/qa/cache/cache');
        $this->assertStringNotContainsString('not found', $this->getActualOutput());
    }

    /**
     * @test
     * Psalm takes a relative cacheDirectory from the directory of its XML too.
     * 3.3.0 did not read it: it looked in `.psalm/cache/` and deleted nothing.
     */
    public function release_psalm_takes_a_relative_cache_directory_from_the_directory_of_its_xml()
    {
        $qa = self::TESTS_PATH . '/qa';
        $this->mkArtifactDir($qa);
        $jobs = [];
        foreach (['outside_qa' => '../.psalm-cache', 'inside_qa' => 'cache'] as $job => $cacheDirectory) {
            $this->mkArtifactDir("$qa/$cacheDirectory");
            file_put_contents("$qa/$cacheDirectory/file.php", 'fake');
            file_put_contents("$qa/$job.xml", "<?xml version=\"1.0\"?>\n<psalm cacheDirectory=\"$cacheDirectory\"/>\n");
            $jobs[$job] = ['type' => 'psalm', 'config' => "$qa/$job.xml", 'paths' => [self::TESTS_PATH . '/src']];
        }
        $this->writeJobConfig($jobs);

        passthru("$this->alfil cache:clear --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertDirectoryDoesNotExist(self::TESTS_PATH . '/.psalm-cache');
        $this->assertDirectoryDoesNotExist("$qa/cache");
        $this->assertStringNotContainsString('not found', $this->getActualOutput());
    }

    /**
     * @test
     * `%rootDir%` is the directory PHPStan is installed in, and the classic
     * way back to the project from it is `%rootDir%/../../..`. cache:clear
     * took it for the directory of the .neon and looked somewhere else.
     */
    public function release_phpstan_takes_root_dir_for_where_phpstan_is_installed()
    {
        $cacheDir = self::TESTS_PATH . '/rootdir-cache';
        $this->mkArtifactDir($cacheDir);
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-rootdir.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);
        $this->writeArtifact(
            self::TESTS_PATH . '/phpstan-rootdir.neon',
            "parameters:\n    tmpDir: %rootDir%/../../../$cacheDir\n"
        );
        file_put_contents("$cacheDir/resultCache.php", 'fake');

        passthru("$this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertFileDoesNotExist("$cacheDir/resultCache.php");
    }

    /**
     * @test
     * PHPStan's `cache/` kept on another volume through a link, with a link to
     * a file outside in it. cache:clear deleted the file the inner link points
     * to and then ended in `rmdir(): Not a directory`. A link is removed and
     * never followed, and the directory that is a link is emptied and stays.
     */
    public function release_phpstan_empties_a_linked_cache_directory_without_following_the_links_in_it()
    {
        $outside = sys_get_temp_dir() . '/alfil-release-cache-links-' . getmypid();
        $tmpDir = "$outside/tmpdir";
        mkdir("$outside/volume/nette.configurator", 0755, true);
        mkdir($tmpDir);
        file_put_contents("$outside/kept.txt", 'kept');
        file_put_contents("$outside/volume/nette.configurator/Container.php", 'fake');
        symlink("$outside/kept.txt", "$outside/volume/link-to-a-file-outside");
        symlink("$outside/volume", "$tmpDir/cache");
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-linked.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);
        $this->writeArtifact(self::TESTS_PATH . '/phpstan-linked.neon', "parameters:\n    tmpDir: $tmpDir\n");

        try {
            passthru("$this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

            $this->assertSame(0, $exitCode, $this->getActualOutput());
            $this->assertSame('kept', @file_get_contents("$outside/kept.txt"));
            $this->assertSame(['.', '..'], scandir("$outside/volume"));
            $this->assertTrue(is_link("$tmpDir/cache"));
        } finally {
            shell_exec('rm -rf ' . escapeshellarg($outside));
        }
    }

    /**
     * @test
     * Adversarial: tmpDir como atributo de un servicio NO es la config de
     * PHPStan. El binario debe ignorarlo y caer al default.
     */
    public function release_phpstan_ignores_tmpdir_inside_services_block()
    {
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-services.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $neon = "services:\n    -\n        class: My\\Service\n        arguments:\n            tmpDir: '/wrong'\nparameters:\n    level: 8\n";
        $this->writeArtifact(self::TESTS_PATH . '/phpstan-services.neon', $neon);
        $defaultCache = $this->ownTmpDir() . '/phpstan';
        $this->mkArtifactDir($defaultCache);
        file_put_contents("$defaultCache/resultCache.php", 'fake');

        passthru("TMPDIR={$this->ownTmpDir()} $this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringNotContainsString('/wrong', $this->getActualOutput());
        $this->assertFileDoesNotExist("$defaultCache/resultCache.php");
    }

    /**
     * @test
     * Matiz UX nuevo: cuando tmpDir trae un placeholder no expandible
     * (%env.X%), el comando reporta "placeholder" en el output.
     */
    public function release_phpstan_surfaces_warning_when_tmpdir_uses_unsupported_placeholder()
    {
        $this->writeJobConfig([
            'phpstan_src' => [
                'type'   => 'phpstan',
                'config' => self::TESTS_PATH . '/phpstan-env.neon',
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $this->writeArtifact(self::TESTS_PATH . '/phpstan-env.neon', "parameters:\n    tmpDir: %env.HOME%/qa-cache\n");

        passthru("TMPDIR={$this->ownTmpDir()} $this->alfil cache:clear phpstan_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('placeholder', $this->getActualOutput());
    }

    /**
     * @test
     * Bug 2 audit: cuando phpunit.xml declara cacheDirectory (10+) y
     * cacheResultFile (legacy), gana cacheDirectory. Antes del fix la
     * precedencia estaba invertida.
     */
    public function release_phpunit_cache_directory_wins_over_cache_result_file()
    {
        $this->writeJobConfig([
            'phpunit_src' => [
                'type'          => 'phpunit',
                'configuration' => self::TESTS_PATH . '/phpunit-both.xml',
                'paths'         => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $xml = '<?xml version="1.0"?><phpunit cacheResultFile="legacy.cache" cacheDirectory="modern.cache"><testsuites/></phpunit>';
        $this->writeArtifact(self::TESTS_PATH . '/phpunit-both.xml', $xml);

        $this->writeArtifact(self::TESTS_PATH . '/modern.cache', 'fake-modern');
        $this->writeArtifact(self::TESTS_PATH . '/legacy.cache', 'fake-legacy');

        passthru("$this->alfil cache:clear phpunit_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/modern.cache');
        $this->assertFileExists(self::TESTS_PATH . '/legacy.cache');
    }

    /**
     * @test
     * Default fixed: rector usa sys_get_temp_dir().'/rector_cached_files',
     * no '/tmp/rector' (incorrecto + no portable).
     */
    public function release_rector_default_targets_sys_temp_rector_cached_files()
    {
        $this->writeJobConfig([
            'rector_src' => [
                'type'  => 'rector',
                'paths' => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $expected = $this->ownTmpDir() . '/rector_cached_files';
        $this->mkArtifactDir($expected);
        file_put_contents("$expected/cache.bin", 'fake');

        passthru("TMPDIR={$this->ownTmpDir()} $this->alfil cache:clear rector_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertDirectoryDoesNotExist($expected);
    }

    /**
     * @test
     * Caso común documentado: cacheDirectory(__DIR__ . '/.cache') resuelve
     * a dirname(rector.php).'/.cache'.
     */
    public function release_rector_regex_resolves_dir_concat()
    {
        $rectorConfig = self::TESTS_PATH . '/rector.php';
        $this->writeArtifact($rectorConfig, "<?php\nreturn function (\$config) { \$config->cacheDirectory(__DIR__ . '/.rector-cache'); };\n");

        $this->writeJobConfig([
            'rector_src' => [
                'type'   => 'rector',
                'config' => $rectorConfig,
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $cacheDir = self::TESTS_PATH . '/.rector-cache';
        $this->mkArtifactDir($cacheDir);
        file_put_contents("$cacheDir/cache.bin", 'fake');

        passthru("$this->alfil cache:clear rector_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertDirectoryDoesNotExist($cacheDir);
    }

    /**
     * @test
     * Escape hatch del último recurso: cuando rector.php usa cacheDirectory
     * con expresión dinámica, el meta-arg cache-dir gana y permite borrar.
     */
    public function release_rector_meta_arg_cache_dir_overrides_unparseable_config()
    {
        $rectorConfig = self::TESTS_PATH . '/rector.php';
        $this->writeArtifact($rectorConfig, "<?php\nreturn function (\$config) { \$config->cacheDirectory(\$dynamicCacheDir); };\n");

        $cacheDir = self::TESTS_PATH . '/forced-cache';
        $this->writeJobConfig([
            'rector_src' => [
                'type'      => 'rector',
                'config'    => $rectorConfig,
                'cache-dir' => $cacheDir,
                'paths'     => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $this->mkArtifactDir($cacheDir);
        file_put_contents("$cacheDir/cache.bin", 'fake');

        passthru("$this->alfil cache:clear rector_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertDirectoryDoesNotExist($cacheDir);
    }

    /**
     * @test
     * Matiz UX accionable: sin meta-arg, el output explica el problema y
     * apunta al `cache-dir` como salida.
     */
    public function release_rector_emits_actionable_warning_when_unparseable_and_no_meta_arg()
    {
        $rectorConfig = self::TESTS_PATH . '/rector.php';
        $this->writeArtifact($rectorConfig, "<?php\nreturn function (\$config) { \$config->cacheDirectory(\$dynamicCacheDir); };\n");

        $this->writeJobConfig([
            'rector_src' => [
                'type'   => 'rector',
                'config' => $rectorConfig,
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        passthru("TMPDIR={$this->ownTmpDir()} $this->alfil cache:clear rector_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('could not parse cacheDirectory', $output);
        $this->assertStringContainsString("'cache-dir'", $output);
    }

    /**
     * @test
     * PHPMD 2.14+ y 3 escriben .phpmd.result-cache.php con --cache y sin
     * --cache-file. Hasta 4.1 el default era .phpmd.result.cache (antes aún
     * .phpmd.cache), así que cache:clear nunca tocaba la caché real.
     */
    public function release_phpmd_default_is_phpmd_result_cache()
    {
        $this->writeJobConfig([
            'phpmd_src' => [
                'type'  => 'phpmd',
                'paths' => [self::TESTS_PATH . '/src'],
                'rules' => 'unusedcode',
            ],
        ]);

        // Defaults relativos: viven en el cwd que ejecuta cache:clear.
        // Mismo patrón que el test base it_clears_specific_job_cache.
        file_put_contents('.phpmd.result-cache.php', 'fake-real');
        file_put_contents('.phpmd.result.cache', 'fake-old-default');

        passthru("$this->alfil cache:clear phpmd_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist('.phpmd.result-cache.php');
        $this->assertFileExists('.phpmd.result.cache');
        @unlink('.phpmd.result.cache');
    }

    /**
     * @test
     * Caso paralelo a Rector: setCacheFile(__DIR__ . '/...') en
     * .php-cs-fixer.php se resuelve y la caché se borra.
     */
    public function release_php_cs_fixer_regex_resolves_set_cache_file_dir_concat()
    {
        $fixerConfig = self::TESTS_PATH . '/.php-cs-fixer.php';
        $this->writeArtifact(
            $fixerConfig,
            "<?php\nreturn (new PhpCsFixer\\Config())->setCacheFile(__DIR__ . '/.fixer.cache');\n"
        );

        $this->writeJobConfig([
            'php_cs_fixer' => [
                'type'   => 'php-cs-fixer',
                'config' => $fixerConfig,
                'paths'  => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $cacheFile = self::TESTS_PATH . '/.fixer.cache';
        $this->writeArtifact($cacheFile, 'fake');

        passthru("$this->alfil cache:clear php_cs_fixer --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist($cacheFile);
    }

    /**
     * @test
     * Aclaración 5: PHPCS aplica last-wins sobre `<arg name="cache">`
     * duplicados, igual que el propio phpcs al cargar el ruleset.
     */
    public function release_phpcs_multiple_cache_args_in_ruleset_last_wins()
    {
        $rulesetPath = self::TESTS_PATH . '/ruleset-multi.xml';
        $xml = "<?xml version=\"1.0\"?>\n<ruleset name=\"Test\">\n    <arg name=\"cache\" value=\"" . self::TESTS_PATH . "/first.cache\"/>\n    <arg name=\"cache\" value=\"" . self::TESTS_PATH . "/second.cache\"/>\n</ruleset>\n";
        $this->writeArtifact($rulesetPath, $xml);

        $this->writeJobConfig([
            'phpcs_src' => [
                'type'     => 'phpcs',
                'standard' => $rulesetPath,
                'paths'    => [self::TESTS_PATH . '/src'],
            ],
        ]);

        $this->writeArtifact(self::TESTS_PATH . '/first.cache', 'fake-first');
        $this->writeArtifact(self::TESTS_PATH . '/second.cache', 'fake-second');

        passthru("$this->alfil cache:clear phpcs_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertFileExists(self::TESTS_PATH . '/first.cache');
        $this->assertFileDoesNotExist(self::TESTS_PATH . '/second.cache');
    }

    /**
     * @test
     * Bug 3 audit: meta-arg con whitespace puro no debe pasarse como path
     * literal; cae al default.
     */
    public function release_meta_arg_cache_dir_with_whitespace_falls_back_to_default()
    {
        $this->writeJobConfig([
            'rector_src' => [
                'type'      => 'rector',
                'cache-dir' => '   ',
                'paths'     => [self::TESTS_PATH . '/src'],
            ],
        ]);

        passthru("TMPDIR={$this->ownTmpDir()} $this->alfil cache:clear rector_src --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        // Default real de Rector — no '   ' literal en stdout.
        $this->assertStringContainsString('rector_cached_files', $output);
        $this->assertStringNotContainsString(': "   "', $output);
    }

    /**
     * @param array<string, array<string, mixed>> $jobs
     */
    private function writeJobConfig(array $jobs): void
    {
        $this->configurationFileBuilder = new \Tests\Utils\ConfigurationFileBuilder($this->path);
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => array_keys($jobs)]])
            ->setV3Jobs($jobs);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
    }

    /**
     * A temp dir for the command alone: the default caches are in it, and the
     * ones in /tmp belong to whoever runs the tests.
     */
    private function ownTmpDir(): string
    {
        $this->mkArtifactDir(self::TESTS_PATH . '/tmp');
        return self::TESTS_PATH . '/tmp';
    }

    private function writeArtifact(string $path, string $content): string
    {
        file_put_contents($path, $content);
        $this->artifacts[] = $path;
        return $path;
    }

    private function mkArtifactDir(string $path): void
    {
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }
        $this->artifacts[] = $path;
    }

    private function removeArtifact(string $path): void
    {
        if (is_dir($path)) {
            $this->removeDirRecursive($path);
            return;
        }
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function removeDirRecursive(string $dir): void
    {
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            if (is_dir($full)) {
                $this->removeDirRecursive($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
