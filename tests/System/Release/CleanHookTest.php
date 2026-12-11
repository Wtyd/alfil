<?php

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * @group release
 */
class CleanHookTest extends ReleaseTestCase
{
    /** @test */
    function it_cleans_a_legacy_githook_and_returns_exit_0()
    {
        file_put_contents(
            '.git/hooks/pre-push',
            $this->phpFileBuilder->build()
        );

        passthru("$this->alfil hook:clean pre-push --legacy", $exitCode);

        $this->assertStringContainsString('Hook pre-push has been deleted', $this->getActualOutput());
        $this->assertEquals(0, $exitCode);
        $this->assertFileDoesNotExist('.git/hooks/pre-push');
    }

    /**
     * @test
     *
     * With a run history in `.githooks/history/`, hook:clean aborted on the
     * directory (unlink) and removed nothing. It removes the hooks and leaves
     * the history alone. This repository keeps its hooks in `.alfil/hooks/`,
     * so the `.githooks/` of a project of before 4.1 is made here and taken
     * away again; hook:clean works on both directories, and ReleaseTestCase
     * puts the repository's own scripts and core.hooksPath back afterwards.
     */
    function it_removes_the_hooks_and_keeps_the_run_history()
    {
        $hadHistory = is_dir('.githooks/history');
        if (!$hadHistory) {
            mkdir('.githooks/history', 0755, true);
        }
        file_put_contents('.githooks/history/release-test-run.json', '{}');
        file_put_contents('.githooks/post-rewrite', "#!/bin/sh\nexit 0\n");

        try {
            passthru("$this->alfil hook:clean 2>&1", $exitCode);

            $this->assertSame(0, $exitCode, $this->getActualOutput());
            $this->assertStringContainsString('Hooks removed and core.hooksPath unset', $this->getActualOutput());
            $this->assertFileDoesNotExist('.githooks/post-rewrite');
            $this->assertFileExists('.githooks/history/release-test-run.json');
            $this->assertSame('', trim((string) shell_exec('git config core.hooksPath 2>/dev/null')));
        } finally {
            @unlink('.githooks/post-rewrite');
            @unlink('.githooks/history/release-test-run.json');
            if (!$hadHistory) {
                @rmdir('.githooks/history');
                @rmdir('.githooks');
            }
        }
    }

    /** @test */
    function it_returns_exit_1_for_invalid_legacy_hook()
    {
        passthru("$this->alfil hook:clean no-valid-hook --legacy", $exitCode);

        $this->assertStringContainsString("is not a valid git hook", $this->getActualOutput());
        $this->assertEquals(1, $exitCode);
    }

    /**
     * @test
     * @dataProvider entriesThatAreNotHooks
     *
     * Whatever is not a hook script stays, and so does the directory that
     * holds it. A dotfile used to stop the command when it removed the
     * directory, as a subdirectory did when it removed the files.
     */
    function it_keeps_what_is_not_a_hook_and_the_directory_with_it(string $entry, bool $isDirectory)
    {
        $path = ".alfil/hooks/$entry";
        if (file_exists($path)) {
            $this->markTestSkipped("This repository already has something at $path.");
        }
        $isDirectory ? mkdir($path, 0755, true) : file_put_contents($path, "kept\n");

        try {
            passthru("$this->alfil hook:clean 2>&1", $exitCode);

            $this->assertSame(0, $exitCode, $this->getActualOutput());
            $this->assertStringContainsString(
                'Hooks removed and core.hooksPath unset. .alfil/hooks/ kept: it holds other files',
                $this->getActualOutput()
            );
            $this->assertFileDoesNotExist('.alfil/hooks/pre-commit');
            $this->assertSame([$isDirectory, !$isDirectory], [is_dir($path), is_file($path)]);
            $this->assertSame('', trim((string) shell_exec('git config core.hooksPath 2>/dev/null')));
        } finally {
            $isDirectory ? @rmdir($path) : @unlink($path);
        }
    }

    public function entriesThatAreNotHooks(): array
    {
        return [
            'an empty directory' => ['reports', true],
            'a dotfile'          => ['.keep-release-test', false],
        ];
    }

    /**
     * @test
     *
     * With nothing but hook scripts in it, the directory goes too, as it
     * always did. The repository's own scripts are put back by ReleaseTestCase.
     */
    function it_removes_the_directory_when_only_hook_scripts_were_in_it()
    {
        foreach (array_diff(scandir('.alfil/hooks') ?: [], ['.', '..']) as $entry) {
            if (!is_file(".alfil/hooks/$entry") || $entry[0] === '.') {
                $this->markTestSkipped("This repository keeps '$entry' in .alfil/hooks/, which hook:clean leaves alone.");
            }
        }

        passthru("$this->alfil hook:clean 2>&1", $exitCode);

        $this->assertSame(0, $exitCode, $this->getActualOutput());
        $this->assertStringContainsString('Hooks directory .alfil/hooks/ removed and core.hooksPath unset', $this->getActualOutput());
        $this->assertDirectoryDoesNotExist('.alfil/hooks');
    }
}
