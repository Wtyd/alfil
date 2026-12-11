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
     * the history alone. The binary works on the repository's own `.githooks/`;
     * ReleaseTestCase puts its scripts and core.hooksPath back afterwards.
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
}
