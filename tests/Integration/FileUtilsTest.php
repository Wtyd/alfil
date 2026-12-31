<?php

namespace Tests\Integration;

use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;
use Tests\Utils\PhpFileBuilder;
use Tests\Utils\TestCase\ConsoleTestCase;
use Tests\Utils\TestCase\SystemTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * Tests FileUtils against a sandboxed git repo created in /tmp. The
 * project's real working tree is never touched — see GitSandboxTrait
 * for the isolation model.
 *
 * @group git
 */
class FileUtilsTest extends ConsoleTestCase
{
    use GitSandboxTrait;

    /** @var string Absolute path inside the sandbox. */
    protected $gitFilesPathTest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGitSandbox();

        // Path layout intentionally keeps a `testsDir/gitTests` segment so the
        // existing deletePathPrefix() helper keeps producing the same relative
        // paths used in the assertions.
        $this->gitFilesPathTest = $this->sandboxDir
            . DIRECTORY_SEPARATOR
            . SystemTestCase::TESTS_PATH
            . DIRECTORY_SEPARATOR
            . 'gitTests';
        mkdir($this->gitFilesPathTest, 0755, true);

        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    /** @test */
    public function it_retrieve_modified_files()
    {
        $fileBuilder = new PhpFileBuilder('NewFile');

        $filename = $this->gitFilesPathTest . '/NewFile.php';
        file_put_contents($filename, $fileBuilder->build());

        shell_exec('git add -f ' . escapeshellarg($filename));

        $gitFiles = $this->app->make(FileUtils::class);

        $modifiedFiles = $gitFiles->getModifiedFiles();

        $this->assertEquals([$this->deletePathPrefix($filename)], $modifiedFiles);
    }

    /** @test */
    public function it_retrieve_an_empty_array_when_there_are_no_modified_files()
    {
        $gitFiles = $this->app->make(FileUtils::class);

        $modifiedFiles = $gitFiles->getModifiedFiles();

        $this->assertEquals([], $modifiedFiles);
    }

    /** @test */
    public function it_retrieve_an_empty_array_when_the_modified_files_there_are_no_added_to_the_git_stage()
    {
        $fileBuilder = new PhpFileBuilder('NewFile');

        file_put_contents($this->gitFilesPathTest . '/NewFile.php', $fileBuilder->build());

        $gitFiles = $this->app->make(FileUtils::class);

        $modifiedFiles = $gitFiles->getModifiedFiles();

        $this->assertEquals([], $modifiedFiles);
    }

    /**
     * Git hands the hook a temporary index with `-a`, `-i` or a path.
     *
     * @test
     * @dataProvider commits
     *
     * @param string[] $expected
     */
    public function the_hook_sees_what_the_commit_takes(string $changes, string $commit, array $expected): void
    {
        $this->repositoryWith(['src/A.php', 'src/B.php', 'lib/L.php']);
        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'file_put_contents(".git/seen", implode("\n", (new \Wtyd\Alfil\Utils\FileUtils())->getModifiedFiles()));';
        mkdir('.git/own-hooks');
        file_put_contents('.git/own-hooks/pre-commit', "#!/bin/sh\n" . PHP_BINARY . ' -r ' . escapeshellarg($script) . "\n");
        chmod('.git/own-hooks/pre-commit', 0755);

        $this->git("$changes && $commit");

        $this->assertFiles($expected, explode("\n", (string) file_get_contents('.git/seen')));
    }

    /** @return array<string, array{0: string, 1: string, 2: string[]}> */
    public function commits(): array
    {
        $edited = 'echo x >> src/A.php && echo x >> src/B.php';
        $staged = "$edited && git add src/A.php";

        return [
            'an edit left unstaged'  => [$staged, 'git commit --quiet -m x', ['src/A.php']],
            'git commit -a'          => ["$edited && echo x > src/New.php", 'git commit --quiet -a -m x', ['src/A.php', 'src/B.php']],
            'git commit <file>'      => [$staged, 'git commit --quiet -m x src/B.php', ['src/B.php']],
            'git commit -i <file>'   => [$staged, 'git commit --quiet -m x -i src/B.php', ['src/A.php', 'src/B.php']],
            'git commit <directory>' => ["$staged && echo x >> lib/L.php", 'git commit --quiet -m x lib', ['lib/L.php']],
            'git commit --amend -a'  => ['echo x >> src/A.php', 'git commit --quiet --amend --no-edit -a', ['src/A.php']],
        ];
    }

    /** @test */
    public function it_excludes_deleted_file_from_modified_files()
    {
        $fileBuilder = new PhpFileBuilder('ToDelete');
        $filename = $this->gitFilesPathTest . '/ToDelete.php';
        file_put_contents($filename, $fileBuilder->build());

        shell_exec('git add -f ' . escapeshellarg($filename));
        shell_exec('git commit --quiet -m "temp: add file for deletion test"');

        shell_exec('git rm ' . escapeshellarg($filename) . ' 2>/dev/null');

        $gitFiles = $this->app->make(FileUtils::class);
        $modifiedFiles = $gitFiles->getModifiedFiles();

        $this->assertNotContains($this->deletePathPrefix($filename), $modifiedFiles);
    }

    /**
     * Git lists all of them as staged, and only one could be opened.
     *
     * @test
     */
    public function what_is_staged_and_is_not_a_file_on_disk_does_not_get_to_the_job(): void
    {
        $commitNested = 'git -C src/nested -c user.name=t -c user.email=t@t commit --quiet --allow-empty -m';
        $this->git("git init --quiet src/nested && $commitNested one");
        $this->repositoryWith(['src/Edited.php', 'src/Kept.php']);
        $this->write(['src/Added.php']);
        symlink('nowhere', 'src/broken-link');
        $this->git("$commitNested two && echo x >> src/Edited.php && echo x >> src/Kept.php && git add .");
        unlink('src/Added.php');
        unlink('src/Edited.php');
        exec('git diff --cached --name-only', $staged);
        $this->assertFiles(['src/Added.php', 'src/Edited.php', 'src/Kept.php', 'src/broken-link', 'src/nested'], $staged);

        $context = ExecutionContext::create(new FileUtils(), null);

        $this->assertSame(['src/Kept.php'], $context->filterFilesForMode(ExecutionMode::FAST, ['src']));
    }

    /** @test */
    public function it_includes_renamed_file_in_modified_files()
    {
        $fileBuilder = new PhpFileBuilder('Original');
        $originalPath = $this->gitFilesPathTest . '/Original.php';
        $renamedPath = $this->gitFilesPathTest . '/Renamed.php';
        file_put_contents($originalPath, $fileBuilder->build());

        shell_exec('git add -f ' . escapeshellarg($originalPath));
        shell_exec('git commit --quiet -m "temp: add file for rename test"');

        shell_exec('git mv -f ' . escapeshellarg($originalPath) . ' ' . escapeshellarg($renamedPath));

        $gitFiles = $this->app->make(FileUtils::class);
        $modifiedFiles = $gitFiles->getModifiedFiles();

        $this->assertContains($this->deletePathPrefix($renamedPath), $modifiedFiles);
    }

    /** @test */
    public function the_branch_diff_adds_what_is_staged_and_nothing_else_of_the_working_tree(): void
    {
        $this->repositoryWith(['src/A.php']);
        $this->write(['src/Committed.php', 'src/Staged.php', 'src/New.php']);
        $this->git(
            'git update-ref refs/remotes/origin/main HEAD && git switch --quiet -c feature'
            . ' && git add src/Committed.php && git commit --quiet -m feature'
            . ' && git add src/Staged.php && echo x >> src/A.php'
        );

        $this->assertFiles(['src/Committed.php', 'src/Staged.php'], (array) (new FileUtils())->getBranchDiffFiles('main'));
    }

    /**
     * They are for `on`. The conditions of a hook look at the branch that is
     * checked out.
     *
     * @test
     * @dataProvider variablesOfTheBranch
     */
    public function the_variables_of_the_ci_do_not_change_the_current_branch(string $variable): void
    {
        $this->repositoryWith(['src/A.php']);
        $this->git('git switch --quiet -c feature/x');
        $before = getenv($variable);
        putenv("$variable=main");

        try {
            $this->assertSame('feature/x', (new FileUtils())->getCurrentBranch());
        } finally {
            putenv($before === false ? $variable : "$variable=$before");
        }
    }

    /** @return array<string, string[]> */
    public function variablesOfTheBranch(): array
    {
        return [
            'GitHub' => ['GITHUB_REF_NAME'],
            'GitLab' => ['CI_COMMIT_REF_NAME'],
            'Alfil'  => ['ALFIL_BRANCH'],
        ];
    }

    /**
     * Whoever runs this may sign their commits or have hooks of their own.
     *
     * @param string[] $files committed
     */
    private function repositoryWith(array $files): void
    {
        $this->write($files);
        $this->git(
            'git config commit.gpgsign false && git config core.hooksPath .git/own-hooks'
            . ' && git add . && git commit --quiet -m base'
        );
    }

    /** @param string[] $files */
    private function write(array $files): void
    {
        foreach ($files as $file) {
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, "<?php\n");
        }
    }

    private function git(string $commands): void
    {
        exec("export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1; ($commands) 2>&1", $output, $exitCode);
        $this->assertSame(0, $exitCode, $commands . "\n" . implode("\n", $output));
    }

    /**
     * @param string[] $expected
     * @param string[] $files
     */
    private function assertFiles(array $expected, array $files): void
    {
        sort($files);
        $this->assertSame($expected, $files);
    }

    /**
     * @param string $path Absolute path inside the sandbox. For example: /tmp/githooks-sandbox-XXXX/testsDir/gitTests/NewFile.php
     *
     * @return string Path relative to repo root. For example: testsDir/gitTests/NewFile.php
     */
    public function deletePathPrefix(string $path): string
    {
        $path = explode(SystemTestCase::TESTS_PATH . '/', $path);

        return SystemTestCase::TESTS_PATH . '/' . $path[1];
    }
}
