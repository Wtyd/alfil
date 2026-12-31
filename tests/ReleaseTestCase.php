<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\PhpFileBuilder;
use Tests\Utils\TestCase\SystemTestCase;
use Tests\Utils\Traits\FileSystemTrait;
use Wtyd\Alfil\Build\Build;

class ReleaseTestCase extends TestCase
{
    use FileSystemTrait;

    public const TESTS_PATH = SystemTestCase::TESTS_PATH;
    /**
     * Executable binary
     *
     * @var string
     */
    protected $alfil = SystemTestCase::TESTS_PATH . DIRECTORY_SEPARATOR . 'alfil';

    /**
     * @var ConfigurationFileBuilder
     */
    protected $configurationFileBuilder;

    /**
     * @var PhpFileBuilder
     */
    protected $phpFileBuilder;

    /**
     * The project's own hook wiring, captured once so any test that installs
     * or cleans hooks can be put back the way it found things.
     *
     * @var array{hooksPath: string, scripts: array<string, string>, gitignore: ?string}|null
     */
    private static $projectHooks = null;

    protected function setUp(): void
    {
        self::rememberProjectHooks();

        $this->deleteDirStructure();

        $this->hiddenConsoleOutput();

        $this->createDirStructure();

        self::copyReleaseBinary();

        $this->configurationFileBuilder = new ConfigurationFileBuilder($this->path);

        $this->phpFileBuilder = new PhpFileBuilder('File');
    }


    protected function tearDown(): void
    {
        // Seven megabytes that say nothing about a failure: builds/ has the original.
        @unlink(SystemTestCase::TESTS_PATH . DIRECTORY_SEPARATOR . 'alfil');
        $this->deleteOrKeepDirStructure();
        @unlink('githooks.php');
        @unlink('alfil.php');
        @unlink('githooks.yml');
        self::restoreProjectHooks();
    }

    /**
     * These tests drive the real binary from the repository root, so the hook
     * commands operate on the repository's own wiring: `hook` writes into
     * `.alfil/hooks/` and sets `core.hooksPath`, `hook:clean` deletes and
     * unsets both. Left alone, a release run strips the project of the
     * pre-commit hook that gates every commit with the QA flow — silently,
     * since git simply stops having a hook to call. `.githooks/` is looked at
     * too: a checkout whose hooks have not been moved yet keeps them there.
     *
     * Captured once per process: the project's wiring does not change between
     * tests, only what the tests do to it.
     */
    private static function rememberProjectHooks(): void
    {
        if (self::$projectHooks !== null) {
            return;
        }

        $scripts = [];
        foreach (array_merge(glob('.alfil/hooks/*') ?: [], glob('.githooks/*') ?: []) as $file) {
            if (is_file($file)) {
                $scripts[$file] = (string) file_get_contents($file);
            }
        }

        self::$projectHooks = [
            'hooksPath' => trim((string) shell_exec('git config core.hooksPath 2>/dev/null')),
            'scripts'   => $scripts,
            // Until 4.0 `conf:init` appended `.githooks/history/` to the
            // project's .gitignore, and these tests run it against ours. It no
            // longer does; kept so a binary of before cannot dirty the file.
            'gitignore' => is_file('.gitignore') ? (string) file_get_contents('.gitignore') : null,
        ];
    }

    private static function restoreProjectHooks(): void
    {
        if (self::$projectHooks === null) {
            return;
        }

        $expected = self::$projectHooks['hooksPath'];
        if (trim((string) shell_exec('git config core.hooksPath 2>/dev/null')) !== $expected) {
            shell_exec($expected === ''
                ? 'git config --unset core.hooksPath 2>/dev/null'
                : 'git config core.hooksPath ' . escapeshellarg($expected));
        }

        foreach (self::$projectHooks['scripts'] as $file => $contents) {
            if (is_file($file) && (string) file_get_contents($file) === $contents) {
                continue;
            }
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            file_put_contents($file, $contents);
            chmod($file, 0755);
        }

        $gitignore = self::$projectHooks['gitignore'];
        if ($gitignore === null) {
            @unlink('.gitignore');
        } elseif ((string) @file_get_contents('.gitignore') !== $gitignore) {
            file_put_contents('.gitignore', $gitignore);
        }
    }

    protected function hiddenConsoleOutput(): void
    {
        $this->setOutputCallback(function () {
        });
    }


    /**
     * Copies de releases candidate to the tests directory. Only copies the version that works in the current php version.
     * Permissions must be setted. Otherwise, the Github Action flow will fail.
     */
    protected static function copyReleaseBinary(): bool
    {
        $build = new Build();
        $origin = $build->getBuildPath() . 'alfil';
        $destiny = SystemTestCase::TESTS_PATH . DIRECTORY_SEPARATOR . 'alfil';
        if (!is_dir(SystemTestCase::TESTS_PATH)) {
            mkdir(SystemTestCase::TESTS_PATH, 0777, true);
        }
        copy($origin, $destiny);
        return chmod($destiny, 0777);
    }
}
