<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Utils\Traits\GitSandboxTrait;
use Wtyd\Alfil\Utils\FileUtils;

/**
 * What is reviewed while a merge is being committed, against real merges.
 *
 * Factor table: tests/Integration/factors-merge-files.md.
 *
 * @group git
 */
class MergeFilterTest extends TestCase
{
    use GitSandboxTrait;

    private const LINES = "1\n2\n3\n4\n5\n6\n7\n8\n9\n";

    /** Resolves every conflict of mergeWithConflicts(), one in each way. */
    private const RESOLVE = 'echo mine > by-hand && git checkout --quiet --theirs with-theirs'
        . ' && git checkout --quiet --ours with-ours && git rm --quiet deleted'
        . ' && echo touched >> retouched && echo new > added && git add .';

    /** Rows A2 to A6 and A11. */
    private const OWN = ['added', 'automatic', 'by-hand', 'retouched', 'with-ours', 'with-theirs'];

    private FileUtils $fileUtils;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGitSandbox();
        // Whoever runs this may sign their commits or have hooks of their own.
        exec('git config commit.gpgsign false && git config core.hooksPath .git/own-hooks');
        $this->fileUtils = $this->fileUtils();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /** @test */
    public function only_what_the_merge_changes_and_what_had_a_conflict_is_reviewed(): void
    {
        $this->mergeWithConflicts();
        $this->git(self::RESOLVE);

        $this->assertFiles(self::OWN, $this->fileUtils->getModifiedFiles());
        $this->assertFiles(self::OWN, $this->fileUtils->getWorktreeDiffFiles());
        $this->assertSame(
            [
                'ℹ Merge in progress: 2 of 7 changed files come as they are from the branch being merged'
                . " and are not reviewed ('merge-files' => 'all' reviews them)",
            ],
            $this->fileUtils->notices
        );
    }

    /** @test */
    public function the_working_tree_keeps_the_open_conflicts_and_the_untracked_files(): void
    {
        $this->mergeWithConflicts();
        file_put_contents('untracked', 'x');

        $this->assertFiles(
            ['automatic', 'by-hand', 'deleted', 'untracked', 'with-ours', 'with-theirs'],
            $this->fileUtils->getWorktreeDiffFiles()
        );
    }

    /** @test */
    public function the_whole_merge_is_reviewed_when_asked_for(): void
    {
        $this->mergeWithConflicts();
        $this->git(self::RESOLVE);

        $this->fileUtils->setReviewWholeMerge(true);

        $all = ['added', 'automatic', 'by-hand', 'only-theirs', 'retouched', 'theirs-new', 'with-theirs'];
        $this->assertFiles($all, $this->fileUtils->getModifiedFiles());
        $this->assertFiles($all, $this->fileUtils->getWorktreeDiffFiles());
        $this->assertSame([], $this->fileUtils->notices);
        $this->assertSame([], $this->fileUtils->getMergedFilesLeftOut());
    }

    /**
     * The list is empty in the four, and only without a merge does it mean that
     * nothing changed: what it leaves out is told apart.
     *
     * @test
     * @dataProvider emptyLists
     */
    public function a_merge_that_brings_every_file_as_it_is_is_told_from_no_changes(string $list, string $options, array $leftOut): void
    {
        $this->branches(['a' => ['a-new' => 'x']]);
        $this->git("git merge --quiet --no-ff $options a");

        $this->assertSame([], $this->fileUtils->$list());
        $this->assertSame($leftOut, $this->fileUtils->getMergedFilesLeftOut());
    }

    public function emptyLists(): array
    {
        return [
            'in progress · the index'        => ['getModifiedFiles', '--no-commit', ['a-new']],
            'in progress · the working tree' => ['getWorktreeDiffFiles', '--no-commit', ['a-new']],
            'committed · the index'          => ['getModifiedFiles', '-m merge', []],
            'committed · the working tree'   => ['getWorktreeDiffFiles', '-m merge', []],
        ];
    }

    /**
     * Both lists may be read in one run: one job in `fast` and another in
     * `fast-dirty`. Each file is told once.
     *
     * @test
     */
    public function what_both_lists_leave_out_is_told_once(): void
    {
        $this->mergeWithConflicts();
        $this->git(self::RESOLVE);

        $this->fileUtils->getModifiedFiles();
        $this->fileUtils->getWorktreeDiffFiles();

        $this->assertFiles(['only-theirs', 'theirs-new'], $this->fileUtils->getMergedFilesLeftOut());
        $this->assertCount(1, $this->fileUtils->notices);
    }

    /** @test */
    public function a_clean_merge_that_was_not_committed_leaves_only_what_was_changed_by_hand(): void
    {
        $this->branches(['a' => ['a-new' => 'x', 'shared' => 'x']]);
        $this->git('git merge --quiet --no-commit --no-ff a && echo y >> shared && git add .');

        $this->assertFiles(['shared'], $this->fileUtils->getModifiedFiles());
    }

    /** @test */
    public function the_files_of_an_octopus_have_to_differ_from_every_parent(): void
    {
        $this->branches(['a' => ['a-new' => 'x'], 'b' => ['b-new' => 'x']]);
        $this->git('git merge --quiet --no-commit --no-ff a b && echo y >> b-new && echo z > mine && git add .');

        $this->assertFiles(['b-new', 'mine'], $this->fileUtils->getModifiedFiles());
    }

    /** @test */
    public function a_merge_in_a_linked_worktree_is_seen_too(): void
    {
        $this->branches(['a' => ['a-new' => 'x', 'shared' => 'x']]);
        $this->git('git worktree add --quiet -b linked wt main');
        chdir('wt');
        $this->git('git merge --quiet --no-commit --no-ff a && echo y >> shared && git add .');

        $this->assertFileExists('.git');
        $this->assertFiles(['shared'], $this->fileUtils->getModifiedFiles());
    }

    /**
     * Git hands the hook a temporary index with `-a`.
     *
     * @test
     * @dataProvider commits
     */
    public function the_hook_of_the_merge_commit_sees_the_same_files(string $stage, string $commit): void
    {
        $this->mergeWithConflicts();
        $this->hookThatWritesWhatItSees('pre-commit');
        $this->git("$stage && $commit");

        $this->assertFiles(self::OWN, explode("\n", (string) file_get_contents('seen')));
    }

    public function commits(): array
    {
        return [
            'git commit'    => [self::RESOLVE, 'git commit --quiet -m merge'],
            'git commit -a' => [
                str_replace('&& git add .', '&& git add added', self::RESOLVE),
                'git commit --quiet -a -m merge',
            ],
        ];
    }

    /**
     * The merge is not recorded yet: nothing tells what comes as it is.
     *
     * @test
     */
    public function the_hook_of_a_merge_without_conflicts_sees_everything_it_brings(): void
    {
        $this->branches(['a' => ['a-new' => 'x', 'shared' => 'x']]);
        $this->hookThatWritesWhatItSees('pre-merge-commit');
        $this->git('git merge --quiet --no-ff -m merge a');

        $this->assertFileDoesNotExist(
            'merge-head',
            'It is git that has changed, not Alfil: ' . trim((string) shell_exec('git --version')) . ' has written MERGE_HEAD'
            . ' by the time it runs pre-merge-commit (2.39 writes it later), so that hook no longer reviews the whole merge.'
        );
        $this->assertFiles(['a-new', 'shared'], explode("\n", (string) file_get_contents('seen')));
    }

    /** @test */
    public function the_commit_after_the_merge_is_an_ordinary_one(): void
    {
        $this->mergeWithConflicts();
        $this->git(self::RESOLVE . ' && git commit --quiet --no-verify -m merge');
        $this->git('echo more >> only-theirs && git add only-theirs');

        $this->assertFiles(['only-theirs'], $this->fileUtils->getModifiedFiles());
        $this->assertSame([], $this->fileUtils->notices);
    }

    /** @test */
    public function a_squashed_merge_is_reviewed_whole(): void
    {
        $this->branches(['a' => ['a-new' => 'x', 'shared' => 'x']]);
        $this->git('git merge --quiet --squash a');

        $this->assertFiles(['a-new', 'shared'], $this->fileUtils->getModifiedFiles());
    }

    /**
     * Git records them in files of their own, not in MERGE_HEAD.
     *
     * @test
     * @dataProvider operationsThatAreNotAMerge
     */
    public function what_a_cherry_pick_or_a_rebase_brings_is_reviewed_whole(string $operation): void
    {
        $this->branches(['a' => ['a-new' => 'x', 'shared' => 'x']]);
        $this->write('main', ['shared']);
        $this->git("git add . && git commit --quiet -m main && ! ($operation) && echo mine > shared && git add shared");

        $this->assertFiles(['a-new', 'shared'], $this->fileUtils->getModifiedFiles());
        $this->assertSame([], $this->fileUtils->notices);
    }

    /** @return array<string, string[]> */
    public function operationsThatAreNotAMerge(): array
    {
        return [
            'git cherry-pick' => ['git cherry-pick a'],
            'git rebase'      => ['git switch --quiet a && git rebase main'],
        ];
    }

    /** The hook writes down the files it is given, in `seen`, and MERGE_HEAD if git has written it, in `merge-head`. */
    private function hookThatWritesWhatItSees(string $event): void
    {
        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'file_put_contents("seen", implode("\n", (new \Wtyd\Alfil\Utils\FileUtils())->getModifiedFiles()));';
        mkdir('.git/own-hooks');
        file_put_contents(
            ".git/own-hooks/$event",
            "#!/bin/sh\ncp .git/MERGE_HEAD merge-head 2>/dev/null\n" . PHP_BINARY . ' -r ' . escapeshellarg($script) . "\n"
        );
        chmod(".git/own-hooks/$event", 0755);
    }

    /** Rows A1 to A8, with the conflicts still open. */
    private function mergeWithConflicts(): void
    {
        foreach (['automatic', 'retouched', 'by-hand', 'with-theirs', 'with-ours', 'deleted', 'only-theirs', 'only-ours'] as $file) {
            file_put_contents($file, self::LINES);
        }
        $this->git('git add . && git commit --quiet -m base && git branch -M main && git switch --quiet -c theirs');
        $this->write('theirs', ['by-hand', 'with-theirs', 'with-ours', 'deleted', 'retouched', 'only-theirs', 'theirs-new']);
        file_put_contents('automatic', self::LINES . "theirs\n");
        $this->git('git add . && git commit --quiet -m theirs && git switch --quiet main');
        $this->write('ours', ['by-hand', 'with-theirs', 'with-ours', 'only-ours']);
        file_put_contents('automatic', "ours\n" . self::LINES);
        $this->git('git rm --quiet deleted && git add . && git commit --quiet -m ours; git merge --quiet theirs; true');
    }

    /** @param string[] $files */
    private function write(string $content, array $files): void
    {
        foreach ($files as $file) {
            file_put_contents($file, "$content\n");
        }
    }

    /**
     * One branch per entry, each with its files, out of the same commit.
     *
     * @param array<string, array<string, string>> $branches
     */
    private function branches(array $branches): void
    {
        $this->write('base', ['shared', 'base']);
        $this->git('git add . && git commit --quiet -m base && git branch -M main');
        foreach ($branches as $branch => $files) {
            $this->git("git switch --quiet -c $branch main");
            foreach ($files as $file => $content) {
                file_put_contents($file, "$content\n");
            }
            $this->git("git add . && git commit --quiet -m $branch && git switch --quiet main");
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

    private function fileUtils(): FileUtils
    {
        return new class extends FileUtils {
            /** @var string[] */
            public array $notices = [];

            protected function emitNotice(string $message): void
            {
                $this->notices[] = $message;
            }
        };
    }
}
