<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * The `.alfil/` directory of 4.1 as the embedded .phar handles it, next to
 * what a project of before keeps in other places (tests/System/Release/factors-4.1.md):
 * the configuration, the hooks and the run history are each looked up in
 * the new location first and in the old one after it, and nothing is moved.
 *
 * In a throwaway git repository (GitSandboxTrait): the hooks are installed
 * for real and a commit has to fire them, and nothing of this may land in
 * the project's own tree. Not tagged `@group git`, which would take the
 * class out of the release pipeline.
 *
 * @group release
 */
class AlfilDirectoryReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $binary;

    protected function setUp(): void
    {
        parent::setUp();

        // Absolute, because the sandbox changes the working directory.
        $this->binary = (string) realpath($this->alfil);

        $this->setUpGitSandbox();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /**
     * A configuration with one job, named so that a run says which file was
     * read, whose pre-commit hook leaves a marker when it fires. The hook
     * calls this very binary.
     */
    private function config(string $path, string $job = 'lint', string $marker = 'hook-fired.marker'): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => $this->binary, 'pre-commit' => ['qa']])
            ->addV3Flow('qa', [$job])
            ->addV3Job($job, 'custom', ['script' => "touch $marker"]);
        $this->writeConfig($path);
    }

    /** Writes what the builder has, in the sandbox. */
    private function writeConfig(string $path): void
    {
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $this->configurationFileBuilder->buildV3Php());
    }

    /**
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function alfil(string $arguments): array
    {
        $stderr = 'stderr.txt';
        exec("$this->binary $arguments 2>$stderr", $stdout, $exitCode);
        $captured = (string) file_get_contents($stderr);
        unlink($stderr);

        return [$exitCode, implode("\n", $stdout), $captured];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $arguments): array
    {
        [, $stdout] = $this->alfil($arguments);
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded, "stdout of '$arguments' must be one JSON document, got: $stdout");

        return $decoded;
    }

    /** Whether a real commit runs the installed pre-commit hook. */
    private function commitFiresTheHook(): bool
    {
        @unlink('hook-fired.marker');
        exec('git commit --allow-empty --quiet -m "release test" 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        return is_file('hook-fired.marker');
    }

    private function hooksPath(): string
    {
        return trim((string) shell_exec('git config core.hooksPath 2>/dev/null'));
    }

    // ── configuration ─────────────────────────────────────────────────────

    /**
     * @test
     * `.alfil/alfil.php` is read before the file of the root, by a run as by
     * `conf:check`, and the file left unread is named.
     */
    public function the_configuration_of_the_alfil_directory_is_read_first(): void
    {
        $this->config('.alfil/alfil.php', 'from_alfil');
        $this->config('alfil.php', 'from_root');

        $check = $this->payload('conf:check --format=json');
        $run = $this->payload('flow qa --format=json');

        $this->assertStringEndsWith('/.alfil/alfil.php', $check['file']['path']);
        $this->assertSame(
            ["'alfil.php' is ignored: '.alfil/alfil.php' takes precedence. Remove it or merge it into '.alfil/alfil.php'."],
            $check['warnings']
        );
        $this->assertSame(['from_alfil'], array_column($run['jobs'], 'name'));
    }

    /**
     * @test
     * @dataProvider whoNamesTheFile
     *
     * The nine commands that read a configuration read the same one, with its
     * override. A hook that read another file than `conf:check` would run what
     * nobody validated.
     */
    public function every_command_reads_the_same_file(string $chosen, string $passedOver, string $option): void
    {
        $this->configOf('chosen', $chosen, 'pre-commit', 2);
        $this->configOf('passed_over', $passedOver, 'pre-push', 7);
        $this->configurationFileBuilder->withoutDefaults()->setV3GlobalOptions(['processes' => 3]);
        $this->writeConfig(substr($chosen, 0, -4) . '.local.php');

        // First, and alone: the other runs leave the same marker.
        $this->alfil("hook:run pre-commit $option");
        $read = ['hook:run' => glob('*.ran')];
        foreach (['flow qa', 'flows qa', 'job chosen'] as $run) {
            $read[$run] = array_column($this->payload("$run --format=json $option")['jobs'], 'name');
        }
        $read['conf:check'] = $this->payload("conf:check --format=json $option")['options']['processes'];
        $read['system:info'] = $this->payload("system:info --format=json $option")['processes'];
        $read['status'] = array_column($this->payload("status --format=json $option")['events'], 'event');
        $read['cache:clear'] = $this->alfil("cache:clear chosen $option")[0];
        $this->alfil("hook $option");
        $read['hook'] = glob('.alfil/hooks/*');

        $this->assertSame([
            'hook:run' => ['chosen.ran'],
            'flow qa' => ['chosen'],
            'flows qa' => ['chosen'],
            'job chosen' => ['chosen'],
            'conf:check' => 3,
            'system:info' => 3,
            'status' => ['pre-commit'],
            'cache:clear' => 0,
            'hook' => ['.alfil/hooks/pre-commit'],
        ], $read);
    }

    /** @return array<string, array{string, string, string}> the file to read, the one to pass over, the option */
    public function whoNamesTheFile(): array
    {
        return [
            'the lookup: .alfil/ over the root' => ['.alfil/alfil.php', 'alfil.php', ''],
            '--config, over .alfil/' => ['the conf/ci.php', '.alfil/alfil.php', "--config='the conf/ci.php'"],
        ];
    }

    /** One job that leaves `<job>.ran`, for one event, with its own number of processes. */
    private function configOf(string $job, string $path, string $event, int $processes): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks([$event => ['qa']])
            ->setV3GlobalOptions(['processes' => $processes])
            ->addV3Flow('qa', [$job])
            ->addV3Job($job, 'custom', ['script' => "touch $job.ran"]);
        $this->writeConfig($path);
    }

    /**
     * @test
     * The paths in the file start where Alfil runs, not where the file is:
     * moving it to `.alfil/` changes neither the tool, nor what it analyses,
     * nor where the report goes.
     */
    public function the_paths_of_the_configuration_start_in_the_working_directory(): void
    {
        foreach (['.' => 'root', '.alfil' => 'beside_the_file', 'sub' => 'sub'] as $directory => $name) {
            mkdir("$directory/src", 0755, true);
            mkdir("$directory/tools");
            touch("$directory/src/$name.php");
            file_put_contents("$directory/tools/ls.sh", "#!/bin/sh\necho \"$name: \$(ls \$1)\"\n");
            chmod("$directory/tools/ls.sh", 0755);
        }
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['reports' => ['json' => 'out/qa.json']])
            ->addV3Flow('qa', ['ls'])
            ->addV3Job('ls', 'custom', ['executable-path' => 'tools/ls.sh', 'paths' => ['src']]);
        $this->writeConfig('.alfil/alfil.php');
        $config = getcwd() . '/.alfil/alfil.php';

        $this->alfil('flow qa');
        chdir('sub');
        $this->alfil("flow qa --config=$config");
        chdir('..');

        $analysed = [];
        foreach (['out/qa.json', '.alfil/out/qa.json', 'sub/out/qa.json'] as $report) {
            $analysed[$report] = is_file($report)
                ? trim(json_decode((string) file_get_contents($report), true)['jobs'][0]['output'])
                : null;
        }
        $this->assertSame([
            'out/qa.json' => 'root: root.php',
            '.alfil/out/qa.json' => null,
            'sub/out/qa.json' => 'sub: sub.php',
        ], $analysed);
    }

    /** @test A project without `.alfil/` reads what it read: the root, with not a word about it. */
    public function a_project_without_the_directory_reads_its_configuration_as_before(): void
    {
        $this->config('alfil.php', 'from_root');

        $check = $this->payload('conf:check --format=json');

        $this->assertStringEndsWith('/alfil.php', $check['file']['path']);
        $this->assertStringNotContainsString('.alfil', $check['file']['path']);
        $this->assertSame([[], []], [$check['warnings'], $check['deprecations']]);
    }

    /** @test The override is read beside the main file: one that did not move with it is named. */
    public function an_override_left_behind_in_the_root_is_reported(): void
    {
        $this->config('.alfil/alfil.php');
        file_put_contents('alfil.local.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['processes' => 3])
            ->buildPhp());

        $check = $this->payload('conf:check --format=json');

        $this->assertSame(
            ["'alfil.local.php' is ignored: '.alfil/alfil.php' takes precedence. Move it to '.alfil/alfil.local.php'."],
            $check['warnings']
        );
        $this->assertNull($check['file']['localPath']);
    }

    /**
     * @test
     * `conf:init` creates the file where the lookup reads it first, and
     * leaves the .gitignore of the project alone.
     */
    public function conf_init_creates_the_configuration_in_the_alfil_directory(): void
    {
        mkdir('qa');
        file_put_contents('qa/alfil.dist.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Job('lint', 'custom', ['script' => 'true'])
            ->buildPhp());

        [$exitCode, $stdout] = $this->alfil('conf:init -n');

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertStringContainsString('Configuration file .alfil/alfil.php has been created', $stdout);
        $this->assertFileExists('.alfil/alfil.php');
        $this->assertFileDoesNotExist('alfil.php');
        $this->assertFileDoesNotExist('.gitignore');
        $this->assertStringEndsWith('/.alfil/alfil.php', $this->payload('conf:check --format=json')['file']['path']);
    }

    // ── run history ───────────────────────────────────────────────────────

    /**
     * @test
     * The history goes to `.alfil/history`, which ignores itself: git lists
     * the configuration beside it and nothing of the history.
     */
    public function the_run_history_is_written_to_the_alfil_directory_and_git_does_not_see_it(): void
    {
        $this->config('.alfil/alfil.php');

        [$exitCode] = $this->alfil('flow qa --save-history');

        $this->assertSame(0, $exitCode);
        $this->assertCount(1, glob('.alfil/history/*.json') ?: []);
        $this->assertDirectoryDoesNotExist('.githooks');
        $untracked = (string) shell_exec('git status --porcelain --untracked-files=all');
        $this->assertStringContainsString('.alfil/alfil.php', $untracked);
        $this->assertStringNotContainsString('history', $untracked);
    }

    /**
     * @test
     * A history recorded before 4.1 is still there for `profile`: its runs
     * and the new ones are one series. The window counts both directories,
     * so the old one empties as its runs leave it.
     */
    public function a_history_recorded_before_is_read_and_rotated_with_the_new_one(): void
    {
        $this->config('alfil.php');
        mkdir('.githooks/history', 0755, true);
        foreach (['20260101-100000', '20260102-100000'] as $stamp) {
            $day = substr($stamp, 0, 4) . '-' . substr($stamp, 4, 2) . '-' . substr($stamp, 6, 2);
            file_put_contents(".githooks/history/$stamp-qa.json", (string) json_encode([
                'version' => 2, 'flow' => 'qa', 'totalTime' => '1.00s', 'passed' => 1, 'failed' => 0, 'skipped' => 0,
                'runtime' => ['startedAt' => "{$day}T10:00:00+00:00"], 'jobs' => [],
            ]));
        }

        $this->alfil('flow qa --save-history');
        $all = $this->payload('profile:list qa --format=json');

        $this->assertCount(3, $all['runs'], 'two recorded before and the one of this run');
        $this->assertCount(2, glob('.githooks/history/*.json') ?: [], 'nothing is moved');
        $this->assertCount(1, glob('.alfil/history/*.json') ?: []);

        // A fourth run under a window of three: the oldest leaves, and it lives in the old directory.
        file_put_contents('alfil.local.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['history-size' => 3])
            ->buildPhp());
        sleep(1);
        $this->alfil('flow qa');

        $this->assertSame(['.githooks/history/20260102-100000-qa.json'], glob('.githooks/history/*.json'));
        $this->assertCount(2, glob('.alfil/history/*.json') ?: []);
        $this->assertCount(3, $this->payload('profile:list qa --format=json')['runs']);
    }

    // ── hooks ─────────────────────────────────────────────────────────────

    /** @test A project without hooks gets them in `.alfil/hooks`, and a commit fires them. */
    public function a_new_project_gets_its_hooks_in_the_alfil_directory(): void
    {
        $this->config('.alfil/alfil.php');

        [$exitCode, $stdout] = $this->alfil('hook');

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertStringContainsString('hooks path: .alfil/hooks (configured via core.hooksPath)', $stdout);
        $this->assertStringNotContainsString('deprecated', $stdout);
        $this->assertFileExists('.alfil/hooks/pre-commit');
        $this->assertDirectoryDoesNotExist('.githooks');
        $this->assertSame('.alfil/hooks', $this->hooksPath());
        $this->assertTrue($this->commitFiresTheHook());
        $this->assertSame(
            ['configured' => true, 'value' => '.alfil/hooks', 'directory' => '.alfil/hooks', 'legacy' => false],
            $this->payload('status --format=json')['hooksPath']
        );
    }

    /** @test The second `hook` finds everything done: the same bytes, still executable, and one value in git. */
    public function installing_the_hooks_twice_is_the_same_as_installing_them_once(): void
    {
        $this->config('.alfil/alfil.php');
        $this->alfil('hook');
        $script = (string) file_get_contents('.alfil/hooks/pre-commit');

        [$exitCode, $stdout] = $this->alfil('hook');

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertSame(['.', '..', 'pre-commit'], scandir('.alfil/hooks'));
        $this->assertSame($script, file_get_contents('.alfil/hooks/pre-commit'));
        $this->assertSame(".alfil/hooks\n", shell_exec('git config --local --get-all core.hooksPath'));
        $this->assertTrue($this->commitFiresTheHook());
    }

    /** @test The script names no job: a commit runs what the configuration says at that moment. */
    public function a_change_in_the_jobs_of_the_flow_needs_no_reinstall(): void
    {
        $this->config('.alfil/alfil.php');
        $this->alfil('hook');
        $this->config('.alfil/alfil.php', 'phpcs', 'changed.marker');

        $this->assertFalse($this->commitFiresTheHook(), 'the job that was there when the hooks were installed');
        $this->assertFileExists('changed.marker');
    }

    /**
     * @test
     * An installation made before 4.1 is used where it is: `hook` rewrites
     * the scripts in `.githooks`, the commit still fires them, and `hook`,
     * `status` and `conf:check` each say the directory is deprecated.
     */
    public function hooks_installed_before_keep_working_in_githooks_and_are_reported_as_deprecated(): void
    {
        $this->config('alfil.php');
        mkdir('.githooks');
        file_put_contents('.githooks/pre-commit', "#!/bin/sh\n# written by a version before 4.1\nexit 0\n");
        chmod('.githooks/pre-commit', 0755);
        shell_exec('git config core.hooksPath .githooks');

        [$exitCode, $stdout] = $this->alfil('hook');

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertStringContainsString('hooks path: .githooks (configured via core.hooksPath)', $stdout);
        $this->assertStringContainsString(
            "'.githooks' is deprecated and will no longer be used in 5.0: run 'alfil hook:clean' and then 'alfil hook' "
            . "to move the hooks to '.alfil/hooks'.",
            $stdout
        );
        $this->assertDirectoryDoesNotExist('.alfil');
        $this->assertSame('.githooks', $this->hooksPath());
        $this->assertTrue($this->commitFiresTheHook());

        $this->assertSame(
            ['configured' => true, 'value' => '.githooks', 'directory' => '.githooks', 'legacy' => true],
            $this->payload('status --format=json')['hooksPath']
        );
        $this->assertStringContainsString('is deprecated and will no longer be used in 5.0', $this->alfil('status')[1]);

        $this->assertSame(
            [['job' => '', 'oldKey' => '.githooks', 'newKey' => '.alfil/hooks', 'removalVersion' => '5.0', 'kind' => 'hooks-directory-rename']],
            $this->payload('conf:check --format=json')['deprecations']
        );
        [$exitCode, , $stderr] = $this->alfil('conf:check');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("Deprecated: '.githooks' is renamed to '.alfil/hooks'. Will be removed in v5.0.", $stderr);
    }

    /**
     * @test
     * `.githooks/history/` holds the run history a version before 4.1 wrote.
     * It was reported as one more hook: orphan, and executable. Neither the
     * JSON payload nor the table of the text report has a row for it.
     */
    public function the_run_history_beside_the_hooks_of_before_is_not_reported_as_a_hook(): void
    {
        $this->config('alfil.php');
        mkdir('.githooks/history', 0755, true);
        file_put_contents('.githooks/history/20260101-100000-qa.json', '{}');
        file_put_contents('.githooks/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod('.githooks/pre-commit', 0755);

        $payload = $this->payload('status --format=json');
        [$exitCode, $text] = $this->alfil('status');

        $this->assertSame('.githooks', $payload['hooksPath']['directory']);
        $this->assertSame(['pre-commit'], array_column($payload['events'], 'event'));
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('| pre-commit', $text);
        $this->assertStringNotContainsString('history', $text);
    }

    /** @test A `.githooks` that only holds the run history is not an installation. */
    public function a_githooks_directory_with_only_the_history_does_not_keep_the_hooks_there(): void
    {
        $this->config('alfil.php');
        mkdir('.githooks/history', 0755, true);
        file_put_contents('.githooks/history/20260101-100000-qa.json', '{}');

        [, $stdout] = $this->alfil('hook');

        $this->assertStringContainsString('hooks path: .alfil/hooks (configured via core.hooksPath)', $stdout);
        $this->assertFileExists('.alfil/hooks/pre-commit');
        $this->assertSame(['.', '..', 'history'], scandir('.githooks'));
    }

    /**
     * @test
     * Moving is the two commands the deprecation names. Afterwards the hooks
     * are in `.alfil/hooks`, a commit fires them, nothing reports a
     * deprecation, and the history of before is where it was.
     */
    public function hook_clean_and_then_hook_move_the_hooks_to_the_alfil_directory(): void
    {
        $this->config('alfil.php');
        mkdir('.githooks/history', 0755, true);
        file_put_contents('.githooks/history/20260101-100000-qa.json', '{}');
        file_put_contents('.githooks/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod('.githooks/pre-commit', 0755);
        shell_exec('git config core.hooksPath .githooks');

        [$cleanExit, $cleaned] = $this->alfil('hook:clean');
        [$hookExit, $installed] = $this->alfil('hook');

        $this->assertSame([0, 0], [$cleanExit, $hookExit], $cleaned . $installed);
        $this->assertStringContainsString('Hooks removed and core.hooksPath unset. .githooks/ kept: it holds other files', $cleaned);
        $this->assertStringContainsString('hooks path: .alfil/hooks (configured via core.hooksPath)', $installed);
        $this->assertStringNotContainsString('deprecated', $installed);
        $this->assertSame(['.', '..', 'history'], scandir('.githooks'));
        $this->assertFileExists('.githooks/history/20260101-100000-qa.json');
        $this->assertSame('.alfil/hooks', $this->hooksPath());
        $this->assertTrue($this->commitFiresTheHook());
        $this->assertSame([], $this->payload('conf:check --format=json')['deprecations']);
    }

    /**
     * @test
     * The clone of someone else, after the team moved the hooks: the scripts
     * arrived in `.alfil/hooks` with the pull, core.hooksPath still says
     * `.githooks`. `status` says what to run, and `hook` fixes it.
     */
    public function a_clone_still_pointing_at_githooks_is_told_to_run_hook(): void
    {
        $this->config('alfil.php');
        $this->alfil('hook');
        shell_exec('git config core.hooksPath .githooks');

        $before = $this->payload('status --format=json')['hooksPath'];
        [, $text] = $this->alfil('status');
        $this->alfil('hook');

        $this->assertSame(
            ['configured' => false, 'value' => '.githooks', 'directory' => '.alfil/hooks', 'legacy' => false],
            $before
        );
        $this->assertStringContainsString("hooks path: .githooks (not .alfil/hooks — run 'alfil hook' to fix)", $text);
        $this->assertSame('.alfil/hooks', $this->hooksPath());
        $this->assertTrue($this->payload('status --format=json')['hooksPath']['configured']);
    }

    /**
     * @test
     * With hooks in both directories `.alfil/hooks` is the one used and the
     * scripts left in `.githooks` are reported, not removed; `hook:clean`
     * then leaves no hook in either and core.hooksPath unset.
     */
    public function hooks_left_in_githooks_are_reported_and_hook_clean_removes_both(): void
    {
        $this->config('alfil.php');
        mkdir('.alfil/hooks', 0755, true);
        mkdir('.githooks');
        file_put_contents('.githooks/pre-commit', "#!/bin/sh\n# left behind\nexit 0\n");

        [, $installed] = $this->alfil('hook');

        $this->assertStringContainsString(
            "'.githooks' still holds hook scripts that are no longer run: '.alfil/hooks' takes precedence. Remove them.",
            $installed
        );
        $this->assertSame("#!/bin/sh\n# left behind\nexit 0\n", file_get_contents('.githooks/pre-commit'));
        $this->assertStringContainsString('no longer run', $this->alfil('status')[1]);

        [$exitCode, $cleaned] = $this->alfil('hook:clean');

        $this->assertSame(0, $exitCode, $cleaned);
        $this->assertStringContainsString('Hooks directory .alfil/hooks/ and .githooks/ removed and core.hooksPath unset', $cleaned);
        $this->assertDirectoryDoesNotExist('.alfil');
        $this->assertDirectoryDoesNotExist('.githooks');
        $this->assertSame('', $this->hooksPath());
    }
}
