<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\HookConfiguration;
use Wtyd\Alfil\Configuration\HookRef;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Hooks\HookEventStatus;
use Wtyd\Alfil\Hooks\HookStatusInspector;

class HookStatusInspectorTest extends UnitTestCase
{
    private string $tempDir;

    private string $originalCwd;

    protected function setUp(): void
    {
        $this->originalCwd = getcwd() ?: sys_get_temp_dir();
        $this->tempDir = sys_get_temp_dir() . '/githooks_inspector_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        shell_exec('git -C ' . escapeshellarg($this->tempDir) . ' init --quiet 2>&1');
        if (!is_dir($this->tempDir . '/.git')) {
            $this->markTestSkipped('git init did not create .git — environment lacks git.');
        }
        chdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        $this->recursiveRemove($this->tempDir);
    }

    /** @test */
    function it_reports_hooks_path_not_configured_when_git_has_no_value()
    {
        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertFalse($report->isHooksPathConfigured());
        $this->assertSame('', $report->getHooksPathValue());
    }

    /**
     * @test
     * @dataProvider hooksPathProvider
     *
     * Table «4.1 · two locations» as status sees it. The directory in use
     * comes from what is on disk; core.hooksPath is only compared with it, so
     * a clone whose value still points at the other directory — the team
     * moved the hooks, this clone has not run `alfil hook` yet — reads as not
     * configured.
     *
     * @param string[] $before hook files that exist, relative to the project (a trailing slash: a directory)
     */
    function it_compares_core_hooks_path_with_the_directory_in_use(
        array $before,
        string $hooksPath,
        bool $configured,
        string $directory,
        bool $legacy,
        bool $leftover
    ) {
        foreach ($before as $entry) {
            if (substr($entry, -1) === '/') {
                mkdir("$this->tempDir/$entry", 0755, true);
                continue;
            }
            @mkdir(dirname("$this->tempDir/$entry"), 0755, true);
            file_put_contents("$this->tempDir/$entry", "#!/bin/sh\nexit 0\n");
        }
        if ($hooksPath !== '') {
            $this->gitConfig('core.hooksPath', $hooksPath);
        }

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertSame(
            ['configured' => $configured, 'value' => $hooksPath, 'directory' => $directory, 'legacy' => $legacy, 'leftover' => $leftover],
            [
                'configured' => $report->isHooksPathConfigured(),
                'value'      => $report->getHooksPathValue(),
                'directory'  => $report->getDirectory(),
                'legacy'     => $report->isLegacyDirectory(),
                'leftover'   => $report->hasLegacyLeftover(),
            ]
        );
    }

    public function hooksPathProvider(): array
    {
        $new = '.alfil/hooks';
        $old = '.githooks';

        return [
            // before, core.hooksPath, configured, directory, legacy, leftover
            'nothing installed, nothing set'              => [[], '', false, $new, false, false],
            'nothing installed, set to the new directory' => [[], $new, true, $new, false, false],
            'nothing installed, a stale .githooks value'  => [[], $old, false, $new, false, false],
            'installed before 4.1, set'                   => [["$old/pre-commit"], $old, true, $old, true, false],
            'installed before 4.1, not set'               => [["$old/pre-commit"], '', false, $old, true, false],
            'installed before 4.1, set to the new one'    => [["$old/pre-commit"], $new, false, $old, true, false],
            'only the history in .githooks'               => [["$old/history/run.json"], $old, false, $new, false, false],
            'installed in .alfil/hooks, set'              => [["$new/pre-commit"], $new, true, $new, false, false],
            'installed in .alfil/hooks, not set'          => [["$new/pre-commit"], '', false, $new, false, false],
            'moved by the team, this clone still on .githooks' => [["$new/pre-commit"], $old, false, $new, false, false],
            'hooks in both, set to the new one'           => [["$new/pre-commit", "$old/pre-commit"], $new, true, $new, false, true],
            'hooks in both, still set to .githooks'       => [["$new/pre-commit", "$old/pre-commit"], $old, false, $new, false, true],
            'an empty .alfil/hooks beside the old hooks'  => [["$new/", "$old/pre-push"], $new, true, $new, false, true],
            'a path of the user'                          => [["$new/pre-commit"], 'custom/path', false, $new, false, false],
        ];
    }

    /** @test The events come from the directory in use: what stays in .githooks is not listed. */
    function it_lists_the_hooks_of_the_directory_in_use_only()
    {
        mkdir($this->tempDir . '/.alfil/hooks', 0755, true);
        file_put_contents($this->tempDir . '/.alfil/hooks/pre-commit', "#!/bin/sh\nexit 0\n");
        $this->installHookFile('pre-push', 0755);

        $events = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('qa', [], [], [])], 'pre-push' => [new HookRef('qa', [], [], [])]])
        )->getEvents();

        $this->assertSame(
            ['pre-commit' => HookEventStatus::STATUS_SYNCED, 'pre-push' => HookEventStatus::STATUS_MISSING],
            array_combine(
                array_map(static fn($event) => $event->getEvent(), $events),
                array_map(static fn($event) => $event->getStatus(), $events)
            )
        );
    }

    /** @test */
    function it_reports_hooks_path_not_configured_when_value_is_different_path()
    {
        $this->gitConfig('core.hooksPath', 'custom/path');

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertFalse($report->isHooksPathConfigured());
        $this->assertSame('custom/path', $report->getHooksPathValue());
    }

    /** @test */
    function it_reports_synced_event_when_configured_and_installed_executable()
    {
        $this->installHookFile('pre-commit', 0755);

        $report = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('phpcs', [], [], [])]])
        );

        $events = $report->getEvents();
        $this->assertCount(1, $events);
        $this->assertSame('pre-commit', $events[0]->getEvent());
        $this->assertSame(HookEventStatus::STATUS_SYNCED, $events[0]->getStatus());
        $this->assertTrue($events[0]->isExecutable());
        $this->assertSame(['phpcs'], $events[0]->getTargets());
    }

    /**
     * @test
     * Not on Windows: Git runs a hook there whatever its mode.
     * @requires OS Linux|Darwin
     */
    function it_reports_synced_but_not_executable_when_file_lacks_exec_permissions()
    {
        $this->installHookFile('pre-commit', 0644);

        $report = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('phpcs', [], [], [])]])
        );

        $events = $report->getEvents();
        $this->assertSame(HookEventStatus::STATUS_SYNCED, $events[0]->getStatus());
        $this->assertFalse($events[0]->isExecutable());
    }

    /**
     * @test
     * @dataProvider scriptContentProvider
     *
     * Factor table C (4.0 rename): a script installed by 3.x keeps the event
     * "synced" by name while calling the removed githooks binary. Flagged for
     * configured and orphan events alike; a missing script is never read.
     */
    function it_flags_installed_scripts_that_call_the_removed_binary(string $script, bool $configured, bool $expected)
    {
        $this->installHookFile('pre-commit', 0755, $script);

        $refs = $configured ? ['pre-commit' => [new HookRef('qa', [], [], [])]] : [];
        $events = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig($refs))->getEvents();

        $this->assertCount(1, $events);
        $this->assertSame($expected, $events[0]->callsRemovedBinary());
    }

    public function scriptContentProvider(): array
    {
        $header = "#!/bin/sh\n# Generated by GitHooks — do not edit manually\n";

        return [
            '3.x default script'                => [$header . "php vendor/bin/githooks hook:run \"\$(basename \"\$0\")\"\n", true, true],
            '3.x custom hooks.command'          => [$header . "php7.4 githooks hook:run \"\$(basename \"\$0\")\"\n", true, true],
            '3.x script, orphan event'          => [$header . "php vendor/bin/githooks hook:run pre-commit\n", false, true],
            '4.0 script'                        => ["#!/bin/sh\nphp vendor/bin/alfil hook:run \"\$(basename \"\$0\")\"\n", true, false],
            'another tool'                      => ["#!/bin/sh\nnpx lint-staged\n", true, false],
            'githooks only in a comment'        => ["#!/bin/sh\n# migrated from githooks\nphp vendor/bin/alfil hook:run x\n", true, false],
            '.githooks path is not the binary'  => ["#!/bin/sh\ncat .githooks/history/last.json\n", true, false],
            'githooks.php is not the binary'    => ["#!/bin/sh\nphp vendor/bin/alfil hook:run --config=githooks.php x\n", true, false],
        ];
    }

    /** @test A configured event whose script is not installed is never read. */
    function it_does_not_flag_a_missing_script()
    {
        $events = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('qa', [], [], [])]])
        )->getEvents();

        $this->assertSame(HookEventStatus::STATUS_MISSING, $events[0]->getStatus());
        $this->assertFalse($events[0]->callsRemovedBinary());
    }

    /** @test */
    function it_reports_missing_event_when_configured_but_not_installed()
    {
        $report = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('phpcs', [], [], [])]])
        );

        $events = $report->getEvents();
        $this->assertCount(1, $events);
        $this->assertSame(HookEventStatus::STATUS_MISSING, $events[0]->getStatus());
        $this->assertFalse($events[0]->isExecutable());
    }

    /** @test */
    function it_reports_orphan_event_when_installed_but_not_configured()
    {
        $this->installHookFile('pre-push', 0755);

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $events = $report->getEvents();
        $this->assertCount(1, $events);
        $this->assertSame('pre-push', $events[0]->getEvent());
        $this->assertSame(HookEventStatus::STATUS_ORPHAN, $events[0]->getStatus());
        $this->assertTrue($events[0]->isExecutable());
    }

    /**
     * @test
     * Not on Windows: Git runs a hook there whatever its mode.
     * @requires OS Linux|Darwin
     */
    function it_reports_orphan_non_executable_when_installed_file_lacks_exec()
    {
        $this->installHookFile('pre-push', 0644);

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $events = $report->getEvents();
        $this->assertSame(HookEventStatus::STATUS_ORPHAN, $events[0]->getStatus());
        $this->assertFalse($events[0]->isExecutable());
    }

    /** @test */
    function it_returns_empty_event_list_when_githooks_directory_missing()
    {
        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertSame([], $report->getEvents());
    }

    /** @test */
    function it_filters_out_dot_and_dotdot_from_installed_events()
    {
        mkdir($this->tempDir . '/.githooks', 0755, true);

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertSame([], $report->getEvents());
    }

    /**
     * @test
     * @dataProvider entryKindProvider
     *
     * Only a regular file is an installed hook: git runs nothing else, and
     * `.githooks/history/` is Alfil's own run history. Factor table: kind of
     * the entry x whether its name is a configured event. A symlink counts as
     * what it points to.
     */
    function it_counts_only_regular_files_as_installed_hooks(string $kind, bool $configured, ?string $expectedStatus)
    {
        $name = $configured ? 'pre-commit' : 'history';
        $this->createEntry($name, $kind);
        $refs = $configured ? ['pre-commit' => [new HookRef('qa', [], [], [])]] : [];

        $events = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig($refs))->getEvents();

        if ($expectedStatus === null) {
            $this->assertSame([], $events);
            return;
        }
        $this->assertCount(1, $events);
        $this->assertSame($name, $events[0]->getEvent());
        $this->assertSame($expectedStatus, $events[0]->getStatus());
        $this->assertSame($expectedStatus !== HookEventStatus::STATUS_MISSING, $events[0]->isExecutable());
    }

    public function entryKindProvider(): array
    {
        return [
            'regular file, configured'             => ['file', true, HookEventStatus::STATUS_SYNCED],
            'regular file, not configured'         => ['file', false, HookEventStatus::STATUS_ORPHAN],
            'directory, configured'                => ['directory', true, HookEventStatus::STATUS_MISSING],
            'directory, not configured (history)'  => ['directory', false, null],
            'symlink to a file, configured'        => ['symlink-to-file', true, HookEventStatus::STATUS_SYNCED],
            'symlink to a file, not configured'    => ['symlink-to-file', false, HookEventStatus::STATUS_ORPHAN],
            'symlink to a directory, configured'   => ['symlink-to-directory', true, HookEventStatus::STATUS_MISSING],
            'symlink to a directory, not configured' => ['symlink-to-directory', false, null],
            'broken symlink, configured'           => ['broken-symlink', true, HookEventStatus::STATUS_MISSING],
            'broken symlink, not configured'       => ['broken-symlink', false, null],
        ];
    }

    /** @test The reported case: the run history sits beside a real hook. */
    function it_ignores_the_run_history_directory_next_to_an_installed_hook()
    {
        $this->installHookFile('pre-commit', 0755);
        $this->createEntry('history', 'directory', '.githooks');

        $events = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('qa', [], [], [])]])
        )->getEvents();

        $this->assertCount(1, $events);
        $this->assertSame('pre-commit', $events[0]->getEvent());
        $this->assertSame(HookEventStatus::STATUS_SYNCED, $events[0]->getStatus());
    }

    /** @test */
    function it_trims_whitespace_from_hooks_path_value()
    {
        // Kills UnwrapTrim mutant on `return trim($output[0])` at line 51.
        // Setting the git config value with surrounding whitespace
        // exercises the trim path; without trim the leading/trailing
        // spaces would end up in the path and the equality check would
        // fail.
        $this->gitConfig('core.hooksPath', '  .githooks  ');

        $report = (new HookStatusInspector($this->tempDir))->inspect($this->buildConfig([]));

        $this->assertSame('.githooks', $report->getHooksPathValue());
    }

    /** @test */
    function it_reports_both_synced_and_orphan_events_together()
    {
        $this->installHookFile('pre-commit', 0755);
        $this->installHookFile('pre-push', 0755);

        $report = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => [new HookRef('phpcs', [], [], [])]])
        );

        $events = $report->getEvents();
        $this->assertCount(2, $events);
        $this->assertSame('pre-commit', $events[0]->getEvent());
        $this->assertSame(HookEventStatus::STATUS_SYNCED, $events[0]->getStatus());
        $this->assertSame('pre-push', $events[1]->getEvent());
        $this->assertSame(HookEventStatus::STATUS_ORPHAN, $events[1]->getStatus());
    }

    /** @test */
    function it_handles_null_hook_configuration()
    {
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [],
            [],
            null,
            new ValidationResult()
        );

        $report = (new HookStatusInspector($this->tempDir))->inspect($config);

        $this->assertSame([], $report->getEvents());
    }

    /** @test */
    function it_exposes_multiple_targets_for_configured_event()
    {
        $refs = [
            new HookRef('phpcs', [], [], []),
            new HookRef('phpstan', [], [], []),
        ];

        $report = (new HookStatusInspector($this->tempDir))->inspect(
            $this->buildConfig(['pre-commit' => $refs])
        );

        $events = $report->getEvents();
        $this->assertSame(['phpcs', 'phpstan'], $events[0]->getTargets());
    }

    /**
     * @param array<string, HookRef[]> $hookRefsByEvent
     */
    private function buildConfig(array $hookRefsByEvent): ConfigurationResult
    {
        $hooks = empty($hookRefsByEvent) ? new HookConfiguration([]) : new HookConfiguration($hookRefsByEvent);

        return new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            ['phpcs' => new JobConfiguration('phpcs', 'phpcs', []), 'phpstan' => new JobConfiguration('phpstan', 'phpstan', [])],
            [],
            $hooks,
            new ValidationResult()
        );
    }

    private function installHookFile(string $event, int $mode, string $content = "#!/bin/sh\nexit 0\n"): void
    {
        $dir = $this->tempDir . '/.githooks';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $event;
        file_put_contents($path, $content);
        chmod($path, $mode);
    }

    /**
     * An entry of the hooks directory of the given kind. Symlink targets live
     * outside it, so they are never entries themselves.
     */
    private function createEntry(string $name, string $kind, string $directory = '.alfil/hooks'): void
    {
        $dir = $this->tempDir . '/' . $directory;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $name;

        if ($kind === 'file') {
            file_put_contents($path, "#!/bin/sh\nexit 0\n");
            chmod($path, 0755);
            return;
        }
        if ($kind === 'directory') {
            mkdir($path, 0755);
            file_put_contents($path . '/20261211-qa.json', '{}');
            return;
        }

        $target = $this->tempDir . '/link-target';
        if ($kind === 'symlink-to-file') {
            file_put_contents($target, "#!/bin/sh\nexit 0\n");
            chmod($target, 0755);
        } elseif ($kind === 'symlink-to-directory') {
            mkdir($target, 0755);
        }
        if (!@symlink($target, $path)) {
            $this->markTestSkipped('This filesystem cannot create symbolic links.');
        }
    }

    private function gitConfig(string $key, string $value): void
    {
        shell_exec(sprintf(
            'git -C %s config %s %s 2>&1',
            escapeshellarg($this->tempDir),
            escapeshellarg($key),
            escapeshellarg($value)
        ));
    }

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
