<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Hooks\HooksDirectory;
use Wtyd\Alfil\Utils\Platform;

/**
 * Tests targeting escaped mutants in HookInstaller:
 * install, installLegacy, clean, cleanLegacy, buildScript, chmod.
 */
class HookInstallerMutationTest extends UnitTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/githooks_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        shell_exec('git -C ' . escapeshellarg($this->tempDir) . ' init --quiet 2>&1');
        if (!is_dir($this->tempDir . '/.git/hooks')) {
            $this->markTestSkipped('git init did not create .git/hooks — environment lacks git.');
        }
    }

    private function readCoreHooksPath(): ?string
    {
        $cmd = 'git -C ' . escapeshellarg($this->tempDir) . ' config --get core.hooksPath ' . Platform::stderrRedirect();
        $out = shell_exec($cmd);
        if ($out === null) {
            return null;
        }
        $trimmed = trim($out);
        return $trimmed === '' ? null : $trimmed;
    }

    protected function tearDown(): void
    {
        $this->recursiveRemove($this->tempDir);
    }

    /** @test */
    public function install_creates_the_hooks_directory_if_not_exists()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit']);

        $this->assertDirectoryExists($this->tempDir . '/.alfil/hooks');
    }

    /** @test */
    public function install_creates_hook_file_for_valid_event()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->install(['pre-commit']);

        $this->assertCount(1, $created);
        $this->assertFileExists($created[0]);
    }

    /** @test */
    public function install_skips_invalid_events()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->install(['pre-commit', 'not-a-valid-hook', 'pre-push']);

        $this->assertCount(2, $created);
        $hookNames = array_map('basename', $created);
        $this->assertContains('pre-commit', $hookNames);
        $this->assertContains('pre-push', $hookNames);
        $this->assertNotContains('not-a-valid-hook', $hookNames);
    }

    /**
     * @test
     * Not on Windows: it has no permission bits.
     * @requires OS Linux|Darwin
     */
    public function install_sets_file_permissions_to_0755()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->install(['pre-commit']);

        $this->assertSame(0755, fileperms($created[0]) & 0777);
    }

    /**
     * @test
     * Not on Windows: it has no permission bits.
     * @requires OS Linux|Darwin
     */
    public function install_sets_the_hooks_directory_permissions_to_0755()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit']);

        $this->assertSame(0755, fileperms($this->tempDir . '/.alfil/hooks') & 0777);
    }

    /** @test */
    public function install_configures_core_hooks_path_to_the_hooks_directory()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit']);

        $this->assertSame('.alfil/hooks', $this->readCoreHooksPath());
    }

    /** @test */
    public function install_preserves_current_working_directory()
    {
        $installer = new HookInstaller($this->tempDir);
        $cwdBefore = getcwd();

        $installer->install(['pre-commit']);

        $this->assertSame($cwdBefore, getcwd());
    }

    /** @test */
    public function install_returns_correct_file_paths()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->install(['pre-commit', 'pre-push']);

        foreach ($created as $path) {
            $this->assertStringStartsWith($this->slashed($this->tempDir . '/.alfil/hooks/'), $this->slashed($path));
        }
    }

    /** @test */
    public function install_with_custom_command_uses_it_in_script()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit'], 'php7.4 vendor/bin/alfil');

        $content = file_get_contents($this->tempDir . '/.alfil/hooks/pre-commit');
        $this->assertStringContainsString('php7.4 vendor/bin/alfil', $content);
    }

    /** @test */
    public function install_with_empty_command_uses_default()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit'], '');

        $content = file_get_contents($this->tempDir . '/.alfil/hooks/pre-commit');
        $this->assertStringContainsString('php vendor/bin/alfil', $content);
    }

    /** @test */
    public function script_contains_shebang_and_hook_run()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->install(['pre-commit']);

        $content = file_get_contents($this->tempDir . '/.alfil/hooks/pre-commit');
        $this->assertStringStartsWith('#!/bin/sh', $content);
        $this->assertStringContainsString('hook:run', $content);
        $this->assertStringContainsString('basename', $content);
    }

    /** @test */
    public function installSingle_returns_path_for_valid_event()
    {
        $installer = new HookInstaller($this->tempDir);

        $path = $installer->installSingle('pre-commit');

        $this->assertNotNull($path);
        $this->assertFileExists($path);
    }

    /** @test */
    public function installSingle_returns_null_for_invalid_event()
    {
        $installer = new HookInstaller($this->tempDir);

        $path = $installer->installSingle('not-a-hook');

        $this->assertNull($path);
    }

    /** @test */
    public function installLegacy_creates_hooks_in_git_hooks_dir()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->installLegacy(['pre-commit']);

        $this->assertCount(1, $created);
        $this->assertStringContainsString('.git/hooks/pre-commit', str_replace(DIRECTORY_SEPARATOR, '/', $created[0]));
        $this->assertFileExists($created[0]);
    }

    /** @test */
    public function installLegacy_returns_empty_when_git_hooks_dir_missing()
    {
        // Create a temp dir without .git/hooks
        $noGitDir = sys_get_temp_dir() . '/githooks_nogit_' . uniqid();
        mkdir($noGitDir, 0755, true);

        $installer = new HookInstaller($noGitDir);
        $created = $installer->installLegacy(['pre-commit']);

        $this->assertEmpty($created);

        $this->recursiveRemove($noGitDir);
    }

    /** @test */
    public function installLegacy_skips_invalid_events()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->installLegacy(['pre-commit', 'invalid-hook']);

        $this->assertCount(1, $created);
    }

    /**
     * @test
     * Not on Windows: it has no permission bits.
     * @requires OS Linux|Darwin
     */
    public function installLegacy_sets_file_permissions_to_0755()
    {
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->installLegacy(['pre-commit']);

        $this->assertSame(0755, fileperms($created[0]) & 0777);
    }

    /** @test */
    public function clean_removes_the_hooks_directory_and_files()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->install(['pre-commit', 'pre-push']);

        $this->assertDirectoryExists($this->tempDir . '/.alfil/hooks');

        $installer->clean();

        $this->assertDirectoryDoesNotExist($this->tempDir . '/.alfil/hooks');
    }

    /**
     * @test
     * @dataProvider foreignEntryProvider
     *
     * A hooks directory also holds what is not a hook — `.githooks/history/`,
     * the run history until 4.0, to begin with. clean() removes the hook
     * scripts (the regular files git would run), leaves everything else
     * alone, and removes the directory only when nothing is left in it. A
     * subdirectory used to abort it on unlink() before core.hooksPath was
     * unset. The same holds in `.alfil/hooks` and in the `.githooks` of an
     * installation made before 4.1.
     */
    public function clean_removes_the_hook_scripts_and_nothing_else(string $directory, ?string $kind, bool $entrySurvives)
    {
        $installer = $this->installerWithHooksIn($directory);
        $entry = $kind === null ? null : $this->createForeignEntry($directory, $kind);

        $outcome = $installer->clean();

        $this->assertFileDoesNotExist("$this->tempDir/$directory/pre-commit");
        $this->assertFileDoesNotExist("$this->tempDir/$directory/pre-push");
        $this->assertNull($this->readCoreHooksPath());
        $this->assertSame(
            $entrySurvives ? ['removed' => [], 'kept' => [$directory]] : ['removed' => [$directory], 'kept' => []],
            $outcome
        );
        $this->assertSame($entrySurvives, is_dir("$this->tempDir/$directory"));
        if ($entry !== null) {
            $this->assertSame($entrySurvives, file_exists($entry) || is_link($entry));
        }
        if ($kind === 'directory') {
            $this->assertFileExists("$this->tempDir/$directory/history/20261211-qa.json");
        }
        if ($kind === 'symlink-to-file') {
            $this->assertFileExists($this->tempDir . '/link-target', 'the link is the hook, not its target');
        }
    }

    public function foreignEntryProvider(): array
    {
        $rows = [];
        foreach ([HooksDirectory::CURRENT, HooksDirectory::LEGACY] as $directory) {
            $rows += [
                "$directory · hook scripts only"            => [$directory, null, false],
                "$directory · history directory with a run" => [$directory, 'directory', true],
                "$directory · empty directory"              => [$directory, 'empty-directory', true],
                "$directory · dotfile"                      => [$directory, 'dotfile', true],
                "$directory · symlink to a directory"       => [$directory, 'symlink-to-directory', true],
                "$directory · broken symlink"               => [$directory, 'broken-symlink', true],
                "$directory · symlink to a file"            => [$directory, 'symlink-to-file', false],
            ];
        }

        return $rows;
    }

    /** @test Nothing to remove, something to keep: still no crash, still unset. */
    public function clean_keeps_a_hooks_directory_that_holds_no_hooks()
    {
        $installer = $this->installerWithHooksIn(HooksDirectory::LEGACY);
        unlink($this->tempDir . '/.githooks/pre-commit');
        unlink($this->tempDir . '/.githooks/pre-push');
        $this->createForeignEntry(HooksDirectory::LEGACY, 'directory');

        $this->assertSame(['removed' => [], 'kept' => ['.githooks']], $installer->clean());

        $this->assertFileExists($this->tempDir . '/.githooks/history/20261211-qa.json');
        $this->assertNull($this->readCoreHooksPath());
    }

    /**
     * @test
     * After a clean no hook of Alfil can fire, wherever it was: both
     * directories lose their scripts, and `.alfil` goes with its hooks when
     * they were all it held.
     */
    public function clean_removes_the_scripts_of_both_directories()
    {
        $installer = $this->installerWithHooksIn(HooksDirectory::LEGACY);
        mkdir($this->tempDir . '/.alfil/hooks', 0755, true);
        $installer->install(['pre-commit']);
        $this->createForeignEntry(HooksDirectory::LEGACY, 'directory');

        $outcome = $installer->clean();

        $this->assertSame(['removed' => ['.alfil/hooks'], 'kept' => ['.githooks']], $outcome);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/.alfil');
        $this->assertSame(['.', '..', 'history'], scandir($this->tempDir . '/.githooks'));
        $this->assertNull($this->readCoreHooksPath());
    }

    /** @test `.alfil` holds more than hooks — the configuration, the history — and stays when it does. */
    public function clean_keeps_the_alfil_directory_when_it_holds_something_else()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->install(['pre-commit']);
        file_put_contents($this->tempDir . '/.alfil/alfil.php', (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->buildPhp());

        $this->assertSame(['removed' => ['.alfil/hooks'], 'kept' => []], $installer->clean());

        $this->assertSame(['.', '..', 'alfil.php'], scandir($this->tempDir . '/.alfil'));
    }

    /**
     * @test
     * @dataProvider installationsFoundProvider
     *
     * Table «4.1 · two locations» as install() sees it: the hooks go to the
     * directory in use and core.hooksPath follows; the other directory is
     * neither written nor emptied, and nothing is ever moved.
     *
     * @param string[] $before files that exist before the install, relative to the project
     * @param string[] $untouched files of $before the install must leave exactly as they were
     */
    public function install_writes_where_the_hooks_already_are(array $before, string $expectedDirectory, array $untouched)
    {
        foreach ($before as $file) {
            @mkdir(dirname("$this->tempDir/$file"), 0755, true);
            file_put_contents("$this->tempDir/$file", "#!/bin/sh\n# as found\n");
        }
        $installer = new HookInstaller($this->tempDir);

        $created = $installer->install(['pre-commit']);

        $this->assertSamePath(["$this->tempDir/$expectedDirectory/pre-commit"], $created);
        $this->assertStringContainsString('hook:run', (string) file_get_contents($created[0]));
        $this->assertSame($expectedDirectory, $this->readCoreHooksPath());
        foreach ($untouched as $file) {
            $this->assertSame("#!/bin/sh\n# as found\n", file_get_contents("$this->tempDir/$file"), $file);
        }
        $other = $expectedDirectory === HooksDirectory::CURRENT ? '.githooks/pre-commit' : '.alfil/hooks';
        if (!in_array($other, $before, true)) {
            $this->assertFileDoesNotExist("$this->tempDir/$other", 'the other directory is not created');
        }
    }

    public function installationsFoundProvider(): array
    {
        return [
            'nothing installed'                        => [[], '.alfil/hooks', []],
            '.githooks with the run history only'      => [['.githooks/history/run.json'], '.alfil/hooks', ['.githooks/history/run.json']],
            '.githooks with a file that is no hook'    => [['.githooks/README.md'], '.alfil/hooks', ['.githooks/README.md']],
            'hooks in .githooks: they stay there'      => [['.githooks/pre-push'], '.githooks', ['.githooks/pre-push']],
            'the same hook in .githooks: regenerated'  => [['.githooks/pre-commit'], '.githooks', []],
            'hooks in .githooks, config in .alfil'     => [['.githooks/pre-push', '.alfil/alfil.php'], '.githooks', ['.githooks/pre-push', '.alfil/alfil.php']],
            'hooks in .alfil/hooks'                    => [['.alfil/hooks/pre-push'], '.alfil/hooks', ['.alfil/hooks/pre-push']],
            'hooks in both: .alfil/hooks, the other left alone' => [
                ['.alfil/hooks/pre-push', '.githooks/pre-commit', '.githooks/pre-push'],
                '.alfil/hooks',
                ['.alfil/hooks/pre-push', '.githooks/pre-commit', '.githooks/pre-push'],
            ],
        ];
    }

    /**
     * An installer whose two hooks live in the given directory: a fresh
     * install for `.alfil/hooks`; for `.githooks`, the installation a version
     * before 4.1 left, which install() then keeps using.
     */
    private function installerWithHooksIn(string $directory): HookInstaller
    {
        if ($directory === HooksDirectory::LEGACY) {
            mkdir($this->tempDir . '/.githooks', 0755);
            file_put_contents($this->tempDir . '/.githooks/pre-commit', "#!/bin/sh\n");
        }
        $installer = new HookInstaller($this->tempDir);
        $installer->install(['pre-commit', 'pre-push']);
        $this->assertFileExists("$this->tempDir/$directory/pre-push");

        return $installer;
    }

    /** @return string path of the entry created inside the hooks directory */
    private function createForeignEntry(string $directory, string $kind): string
    {
        $dir = "$this->tempDir/$directory";
        $target = $this->tempDir . '/link-target';

        switch ($kind) {
            case 'directory':
                mkdir("$dir/history", 0755);
                file_put_contents("$dir/history/20261211-qa.json", '{}');
                return "$dir/history";
            case 'empty-directory':
                mkdir("$dir/history", 0755);
                return "$dir/history";
            case 'dotfile':
                file_put_contents("$dir/.gitignore", "history/\n");
                return "$dir/.gitignore";
            case 'symlink-to-file':
                file_put_contents($target, "#!/bin/sh\nexit 0\n");
                break;
            case 'symlink-to-directory':
                mkdir($target, 0755);
                break;
        }
        if (!@symlink($target, "$dir/linked")) {
            $this->markTestSkipped('This filesystem cannot create symbolic links.');
        }
        return "$dir/linked";
    }

    /** @test */
    public function clean_does_not_crash_when_no_hooks_directory_exists()
    {
        $installer = new HookInstaller($this->tempDir);

        $installer->clean();

        $this->assertDirectoryDoesNotExist($this->tempDir . '/.alfil/hooks');
    }

    /** @test */
    public function clean_unsets_core_hooks_path()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->install(['pre-commit']);
        $this->assertSame('.alfil/hooks', $this->readCoreHooksPath());

        $installer->clean();

        $this->assertNull($this->readCoreHooksPath());
    }

    /** @test */
    public function clean_preserves_current_working_directory()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->install(['pre-commit']);
        $cwdBefore = getcwd();

        $installer->clean();

        $this->assertSame($cwdBefore, getcwd());
    }

    /** @test */
    public function cleanLegacy_removes_specified_events()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->installLegacy(['pre-commit', 'pre-push']);

        $installer->cleanLegacy(['pre-commit']);

        $this->assertFileDoesNotExist($this->tempDir . '/.git/hooks/pre-commit');
        $this->assertFileExists($this->tempDir . '/.git/hooks/pre-push');
    }

    /** @test */
    public function cleanLegacy_with_empty_events_removes_all_known_hooks()
    {
        $installer = new HookInstaller($this->tempDir);
        $installer->installLegacy(['pre-commit', 'pre-push']);

        $installer->cleanLegacy([]);

        $this->assertFileDoesNotExist($this->tempDir . '/.git/hooks/pre-commit');
        $this->assertFileDoesNotExist($this->tempDir . '/.git/hooks/pre-push');
    }

    /** @test */
    public function cleanLegacy_does_not_crash_on_nonexistent_files()
    {
        $installer = new HookInstaller($this->tempDir);

        // Should not throw even if files don't exist
        $installer->cleanLegacy(['pre-commit', 'pre-push']);

        $this->assertTrue(true); // No exception thrown
    }

    // Helper

    private function recursiveRemove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->recursiveRemove($path);
            } else {
                $this->removeLink($path);
            }
        }
        rmdir($dir);
    }
}
