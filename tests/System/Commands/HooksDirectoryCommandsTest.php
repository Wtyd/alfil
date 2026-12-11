<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Doubles\HookInstallerFake;
use Tests\Doubles\HookStatusInspectorFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Hooks\HooksDirectory;
use Wtyd\Alfil\Hooks\HookStatusInspector;

/**
 * `.alfil/hooks` and the `.githooks` of an installation made before 4.1, as
 * `hook`, `status`, `hook:clean` and `conf:check` deal with them
 * (tests/Unit/Hooks/factors-githooks-entries.md, table «4.1 · two locations»).
 * The installation found decides: nothing is ever moved by a command the
 * user did not run for that.
 */
class HooksDirectoryCommandsTest extends SystemTestCase
{
    private const NEW_DIR = HooksDirectory::CURRENT;

    private const OLD_DIR = HooksDirectory::LEGACY;

    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /**
     * @param string[] $files relative to the tests path; a trailing slash makes a directory
     */
    private function given(array $files): void
    {
        foreach ($files as $file) {
            if (substr($file, -1) === '/') {
                mkdir("$this->path/$file", 0777, true);
                continue;
            }
            @mkdir(dirname("$this->path/$file"), 0777, true);
            file_put_contents("$this->path/$file", "#!/bin/sh\n# as found\n");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runJson(string $command): array
    {
        ob_start();
        $this->artisan($command)->run();
        $decoded = json_decode(trim((string) ob_get_clean()), true);
        $this->assertIsArray($decoded, 'the command must print one JSON document');

        return $decoded;
    }

    // ── hook ──────────────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider installationsFound
     *
     * @param string[] $before
     */
    public function hook_installs_where_the_hooks_already_are(array $before, string $directory, bool $deprecated, bool $leftover): void
    {
        $this->given($before);

        $command = $this->artisan("hook --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("hooks path: $directory (configured via core.hooksPath)");
        $deprecated
            ? $command->containsStringInOutput(HooksDirectory::deprecationNotice())
            : $command->notContainsStringInOutput('is deprecated');
        $leftover
            ? $command->containsStringInOutput(HooksDirectory::leftoverNotice())
            : $command->notContainsStringInOutput('no longer run');
        $command->run();

        $this->assertStringContainsString('hook:run', (string) file_get_contents("$this->path/$directory/pre-commit"));
        /** @var HookInstallerFake $installer */
        $installer = $this->app->make(HookInstaller::class);
        $this->assertSame($directory, $installer->hooksPath);
    }

    /**
     * @return array<string, array{string[], string, bool, bool}>
     */
    public function installationsFound(): array
    {
        return [
            'a project without hooks'                 => [[], self::NEW_DIR, false, false],
            'only the run history in .githooks'       => [['.githooks/history/run.json'], self::NEW_DIR, false, false],
            'hooks installed before 4.1'              => [['.githooks/pre-commit'], self::OLD_DIR, true, false],
            'another hook installed before 4.1'       => [['.githooks/pre-push', '.githooks/history/run.json'], self::OLD_DIR, true, false],
            'hooks already in .alfil/hooks'           => [['.alfil/hooks/pre-commit'], self::NEW_DIR, false, false],
            'hooks in both'                           => [['.alfil/hooks/pre-commit', '.githooks/pre-commit'], self::NEW_DIR, false, true],
            'an empty .alfil/hooks made to move them' => [['.alfil/hooks/', '.githooks/pre-commit'], self::NEW_DIR, false, true],
        ];
    }

    /** @test The installation of before 4.1 is regenerated in place: nothing appears in .alfil. */
    public function hook_never_creates_the_new_directory_beside_an_installation_made_before(): void
    {
        $this->given(['.githooks/pre-commit', '.githooks/pre-push']);

        $this->artisan("hook --config=$this->configPath")->assertExitCode(0);

        $this->assertDirectoryDoesNotExist($this->path . '/.alfil');
        $this->assertSame("#!/bin/sh\n# as found\n", file_get_contents($this->path . '/.githooks/pre-push'), 'a hook the configuration does not declare is left alone');
    }

    /** @test A leftover is reported, never removed. */
    public function hook_leaves_the_scripts_left_in_githooks_as_they_are(): void
    {
        $this->given(['.alfil/hooks/', '.githooks/pre-commit']);

        $this->artisan("hook --config=$this->configPath")->assertExitCode(0);

        $this->assertSame("#!/bin/sh\n# as found\n", file_get_contents($this->path . '/.githooks/pre-commit'));
    }

    // ── status ────────────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider statusLines
     *
     * @param string[] $before
     * @param string[] $expected lines the report must carry
     * @param string[] $unexpected fragments it must not
     */
    public function status_names_the_directory_in_use_and_what_needs_attention(
        array $before,
        string $hooksPath,
        array $expected,
        array $unexpected
    ): void {
        $this->given($before);
        /** @var HookStatusInspectorFake $inspector */
        $inspector = $this->app->make(HookStatusInspector::class);
        $inspector->setHooksPathValue($hooksPath);

        $command = $this->artisan("status --config=$this->configPath")->assertExitCode(0);
        foreach ($expected as $line) {
            $command->containsStringInOutput($line);
        }
        foreach ($unexpected as $fragment) {
            $command->notContainsStringInOutput($fragment);
        }
    }

    /**
     * @return array<string, array{string[], string, string[], string[]}>
     */
    public function statusLines(): array
    {
        $deprecation = HooksDirectory::deprecationNotice();
        $leftover = HooksDirectory::leftoverNotice();

        return [
            'installed in .alfil/hooks' => [
                ['.alfil/hooks/pre-commit'], '.alfil/hooks',
                ['hooks path: .alfil/hooks (configured via core.hooksPath)', '| pre-commit | synced'],
                ['deprecated', 'no longer run'],
            ],
            'installed before 4.1' => [
                ['.githooks/pre-commit'], '.githooks',
                ['hooks path: .githooks (configured via core.hooksPath)', $deprecation, '| pre-commit | synced'],
                ['no longer run'],
            ],
            'nothing installed' => [
                [], '',
                ["hooks path: not configured (run 'alfil hook' to install)", '| pre-commit | missing'],
                ['deprecated', 'no longer run'],
            ],
            'moved by the team, this clone still points at .githooks' => [
                ['.alfil/hooks/pre-commit'], '.githooks',
                ["hooks path: .githooks (not .alfil/hooks — run 'alfil hook' to fix)", '| pre-commit | synced'],
                ['deprecated'],
            ],
            'hooks left in .githooks' => [
                ['.alfil/hooks/pre-commit', '.githooks/pre-commit'], '.alfil/hooks',
                ['hooks path: .alfil/hooks (configured via core.hooksPath)', $leftover],
                ['is deprecated'],
            ],
            'installed before 4.1, core.hooksPath lost' => [
                ['.githooks/pre-commit'], '',
                ["hooks path: not configured (run 'alfil hook' to install)", $deprecation, '| pre-commit | synced'],
                [],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider hooksPathPayloads
     *
     * @param string[] $before
     * @param array{configured: bool, value: string, directory: string, legacy: bool} $expected
     */
    public function status_json_carries_the_directory_in_use(array $before, string $hooksPath, array $expected): void
    {
        $this->given($before);
        /** @var HookStatusInspectorFake $inspector */
        $inspector = $this->app->make(HookStatusInspector::class);
        $inspector->setHooksPathValue($hooksPath);

        $payload = $this->runJson("status --format=json --config=$this->configPath");

        $this->assertSame([1, $expected], [$payload['version'], $payload['hooksPath']]);
    }

    /**
     * @return array<string, array{string[], string, array{configured: bool, value: string, directory: string, legacy: bool}}>
     */
    public function hooksPathPayloads(): array
    {
        return [
            'installed in .alfil/hooks' => [
                ['.alfil/hooks/pre-commit'], '.alfil/hooks',
                ['configured' => true, 'value' => '.alfil/hooks', 'directory' => '.alfil/hooks', 'legacy' => false],
            ],
            'installed before 4.1' => [
                ['.githooks/pre-commit'], '.githooks',
                ['configured' => true, 'value' => '.githooks', 'directory' => '.githooks', 'legacy' => true],
            ],
            'nothing installed' => [
                [], '',
                ['configured' => false, 'value' => '', 'directory' => '.alfil/hooks', 'legacy' => false],
            ],
            'this clone still points at .githooks' => [
                ['.alfil/hooks/pre-commit'], '.githooks',
                ['configured' => false, 'value' => '.githooks', 'directory' => '.alfil/hooks', 'legacy' => false],
            ],
        ];
    }

    // ── hook:clean ────────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider cleanOutcomes
     *
     * @param string[] $before
     * @param string[] $left what is still there afterwards, relative to the tests path
     */
    public function hook_clean_removes_the_hooks_of_both_directories(array $before, string $message, array $left): void
    {
        $this->given($before);

        $this->artisan('hook:clean')
            ->assertExitCode(0)
            ->containsStringInOutput($message);

        foreach ($before as $file) {
            $this->assertSame(in_array($file, $left, true), file_exists("$this->path/$file"), $file);
        }
        foreach (['.alfil/hooks', '.alfil', '.githooks'] as $directory) {
            $this->assertSame(in_array($directory, $left, true), is_dir("$this->path/$directory"), $directory);
        }
        /** @var HookInstallerFake $installer */
        $installer = $this->app->make(HookInstaller::class);
        $this->assertSame(1, $installer->unsetHooksPathCalls);
    }

    /**
     * @return array<string, array{string[], string, string[]}>
     */
    public function cleanOutcomes(): array
    {
        return [
            'nothing installed' => [[], 'No hooks directory to remove. core.hooksPath unset', []],
            'hooks in .alfil/hooks' => [
                ['.alfil/hooks/pre-commit', '.alfil/hooks/pre-push'],
                'Hooks directory .alfil/hooks/ removed and core.hooksPath unset',
                [],
            ],
            'hooks in .alfil/hooks, the configuration beside them' => [
                ['.alfil/hooks/pre-commit', '.alfil/alfil.php'],
                'Hooks directory .alfil/hooks/ removed and core.hooksPath unset',
                ['.alfil/alfil.php', '.alfil'],
            ],
            'hooks installed before 4.1' => [
                ['.githooks/pre-commit'],
                'Hooks directory .githooks/ removed and core.hooksPath unset',
                [],
            ],
            'hooks in both' => [
                ['.alfil/hooks/pre-commit', '.githooks/pre-commit'],
                'Hooks directory .alfil/hooks/ and .githooks/ removed and core.hooksPath unset',
                [],
            ],
            'hooks in both, the run history in .githooks' => [
                ['.alfil/hooks/pre-commit', '.githooks/pre-commit', '.githooks/history/run.json'],
                'Hooks removed and core.hooksPath unset. .githooks/ kept: it holds other files',
                ['.githooks/history/run.json', '.githooks'],
            ],
            'the run history in .alfil, beside the hooks' => [
                ['.alfil/hooks/pre-commit', '.alfil/history/run.json'],
                'Hooks directory .alfil/hooks/ removed and core.hooksPath unset',
                ['.alfil/history/run.json', '.alfil'],
            ],
        ];
    }

    // ── conf:check ────────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider deprecatedInstallations
     *
     * @param string[] $before
     */
    public function conf_check_reports_hooks_still_in_githooks_as_a_deprecation(array $before, bool $deprecated): void
    {
        $this->given($before);

        $payload = $this->runJson("conf:check --format=json --config=$this->configPath");

        $deprecation = [
            'job' => '', 'oldKey' => '.githooks', 'newKey' => '.alfil/hooks', 'removalVersion' => '5.0',
            'kind' => 'hooks-directory-rename',
        ];
        $this->assertSame($deprecated ? [$deprecation] : [], $payload['deprecations']);
        $this->assertTrue($payload['valid'], 'a deprecation never makes the configuration invalid');
    }

    /**
     * @return array<string, array{string[], bool}>
     */
    public function deprecatedInstallations(): array
    {
        return [
            'nothing installed'                 => [[], false],
            'hooks installed before 4.1'        => [['.githooks/pre-commit'], true],
            'only the run history in .githooks' => [['.githooks/history/run.json'], false],
            'hooks in .alfil/hooks'             => [['.alfil/hooks/pre-commit'], false],
            'hooks in both: the new one is used' => [['.alfil/hooks/pre-commit', '.githooks/pre-commit'], false],
        ];
    }

    // ── moving ────────────────────────────────────────────────────────────

    /**
     * @test
     *
     * The way from one to the other is the two commands the deprecation
     * names: `hook:clean` takes the scripts out of .githooks and leaves the
     * rest of it alone, and `hook`, finding no installation there any more,
     * installs in .alfil/hooks. The run history stays where it was, still
     * read.
     */
    public function hook_clean_and_then_hook_move_an_installation_to_the_new_directory(): void
    {
        $this->given(['.githooks/pre-commit', '.githooks/history/20261211-100000-qa.json']);

        $this->artisan('hook:clean')->assertExitCode(0);
        $this->artisan("hook --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('hooks path: .alfil/hooks (configured via core.hooksPath)')
            ->notContainsStringInOutput('is deprecated');

        $this->assertFileExists($this->path . '/.alfil/hooks/pre-commit');
        $this->assertSame(['.', '..', 'history'], scandir($this->path . '/.githooks'));
        $this->assertFileExists($this->path . '/.githooks/history/20261211-100000-qa.json');
        /** @var HookInstallerFake $installer */
        $installer = $this->app->make(HookInstaller::class);
        $this->assertSame('.alfil/hooks', $installer->hooksPath);
    }
}
