<?php

namespace Tests\System\Commands;

use Tests\Doubles\HookInstallerFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Utils\Storage;

class CleanHookCommandTest extends SystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::makeDirectory('.git/hooks', 0777, true);
    }

    /** @test */
    function it_deletes_the_precommit_hook_as_default()
    {
        Storage::put('/.git/hooks/pre-commit', '');

        $this->artisan('hook:clean --legacy')
            ->containsStringInOutput('Hook pre-commit has been deleted')
            ->assertExitCode(0);
    }

    public function hooksProvider()
    {
        return [
            'applypatch-msg' => ['applypatch-msg'],
            'pre-applypatch' => ['pre-applypatch'],
            'post-applypatch' => ['post-applypatch'],
            'pre-commit' => ['pre-commit'],
            'pre-merge-commit' => ['pre-merge-commit'],
            'prepare-commit-msg' => ['prepare-commit-msg'],
            'commit-msg' => ['commit-msg'],
            'post-commit' => ['post-commit'],
            'pre-rebase' => ['pre-rebase'],
            'post-checkout' => ['post-checkout'],
            'post-merge' => ['post-merge'],
            'pre-push' => ['pre-push'],
            'pre-receive' => ['pre-receive'],
            'update' => ['update'],
            'proc-receive' => ['proc-receive'],
            'post-receive' => ['post-receive'],
            'post-update' => ['post-update'],
            'reference-transaction' => ['reference-transaction'],
            'push-to-checkout' => ['push-to-checkout'],
            'pre-auto-gc' => ['pre-auto-gc'],
            'post-rewrite' => ['post-rewrite'],
            'sendemail-validate' => ['sendemail-validate'],
            'fsmonitor-watchman' => ['fsmonitor-watchman'],
            'p4-changelist' => ['p4-changelist'],
            'p4-prepare-changelist' => ['p4-prepare-changelist'],
            'p4-post-changelist' => ['p4-post-changelist'],
            'p4-pre-submit' => ['p4-pre-submit'],
            'post-index-change' => ['post-index-change'],
        ];
    }

    /**
     * @test
     * @dataProvider hooksProvider
     */
    function it_deletes_the_hook_passed_as_argument($hook)
    {
        Storage::put("/.git/hooks/$hook", '');

        $this->artisan("hook:clean $hook --legacy")
            ->containsStringInOutput("Hook $hook has been deleted")
            ->assertExitCode(0);
    }

    /** @test */
    function it_does_not_delete_a_hook_that_cannot_be_found()
    {
        $this->artisan('hook:clean pre-commit --legacy')
            ->containsStringInOutput('The hook pre-commit cannot be deleted because it cannot be found')
            ->assertExitCode(1);
    }

    /** @test */
    function v3_mode_removes_githooks_directory_and_unsets_hooks_path()
    {
        mkdir($this->path . '/.githooks', 0777, true);
        file_put_contents($this->path . '/.githooks/pre-commit', '#!/bin/sh');
        file_put_contents($this->path . '/.githooks/pre-push', '#!/bin/sh');

        $this->artisan('hook:clean')
            ->containsStringInOutput('Hooks directory .githooks/ removed and core.hooksPath unset')
            ->assertExitCode(0);

        $this->assertDirectoryDoesNotExist($this->path . '/.githooks');

        /** @var HookInstallerFake $installer */
        $installer = $this->app->make(HookInstaller::class);
        $this->assertSame(1, $installer->unsetHooksPathCalls);
    }

    /**
     * @test
     * The run history lives in .githooks/history/. hook:clean aborted on it
     * (unlink on a directory) before removing anything; it removes the hooks
     * and leaves the history where it is.
     */
    function v3_mode_removes_the_hooks_and_keeps_the_run_history()
    {
        mkdir($this->path . '/.githooks/history', 0777, true);
        file_put_contents($this->path . '/.githooks/pre-commit', '#!/bin/sh');
        file_put_contents($this->path . '/.githooks/history/20261211-qa.json', '{}');

        $this->artisan('hook:clean')
            ->containsStringInOutput('Hooks removed and core.hooksPath unset. .githooks/ kept: it holds other files')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->path . '/.githooks/pre-commit');
        $this->assertFileExists($this->path . '/.githooks/history/20261211-qa.json');

        /** @var HookInstallerFake $installer */
        $installer = $this->app->make(HookInstaller::class);
        $this->assertSame(1, $installer->unsetHooksPathCalls);
    }

    /** @test */
    function it_does_not_delete_a_no_valid_hook()
    {
        $noSupportedHook = 'no-valid';

        $supportedHooks = [
            'applypatch-msg',
            'pre-applypatch',
            'post-applypatch',
            'pre-commit',
            'pre-merge-commit',
            'prepare-commit-msg',
            'commit-msg',
            'post-commit',
            'pre-rebase',
            'post-checkout',
            'post-merge',
            'pre-push',
            'pre-receive',
            'update',
            'proc-receive',
            'post-receive',
            'post-update',
            'reference-transaction',
            'push-to-checkout',
            'pre-auto-gc',
            'post-rewrite',
            'sendemail-validate',
            'fsmonitor-watchman',
            'p4-changelist',
            'p4-prepare-changelist',
            'p4-post-changelist',
            'p4-pre-submit',
            'post-index-change',
        ];

        $supportedHooks2String = implode(', ', $supportedHooks);
        $this->artisan("hook:clean $noSupportedHook --legacy")
            ->containsStringInOutput("'$noSupportedHook' is not a valid git hook. Available hooks are:")
            ->containsStringInOutput($supportedHooks2String)
            ->assertExitCode(1);

        $supportedHooksInOutput = explode(',', $this->getActualOutput());

        //Verifies that neither hook has been forgotten
        $this->assertCount(count($supportedHooks), $supportedHooksInOutput);
    }
}
