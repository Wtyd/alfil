<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Utils\Traits\GitSandboxTrait;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\MergeBaseFinder;

/**
 * The common commit of the branch and the main one, in every kind of clone a
 * CI runner may leave behind. Real git and a `file://` remote, which honours
 * the depth of a clone (a plain path does not).
 *
 * Factor table: tests/Integration/factors-merge-base.md.
 *
 * @group git
 */
class MergeBaseFinderTest extends TestCase
{
    use GitSandboxTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGitSandbox();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider clonesWhereItIsFound
     */
    public function it_finds_the_common_commit(
        string $cloneOptions,
        int $mainAhead,
        int $branchAhead,
        string $afterCloning,
        bool $fetches
    ): void {
        $base = $this->remoteWith($mainAhead, $branchAhead);
        $this->cloneInto($cloneOptions);
        shell_exec("true; $afterCloning");

        $finder = new MergeBaseFinder();
        $found = $finder->find('main');

        $this->assertSame($base, $found, $found === $base ? '' : $this->diagnosis());
        $this->assertNull($finder->getFailure(), 'Found: no reason to report');
        $this->assertSame($fetches, $this->somethingWasFetched(), 'Whether it had to fetch');
    }

    public function clonesWhereItIsFound(): array
    {
        $shallow = '--depth=1 --branch feature';
        $asLocalCommit = 'git -c user.name=t -c user.email=t@t commit --allow-empty --quiet -m local';
        // The protocol a server had to speak before git 2.18: it only serves
        // the commits it advertises, not any one by its id.
        $oldServer = 'git config protocol.version 0; git checkout --quiet --detach; ' . $asLocalCommit
            . '; git -C ../origin update-ref refs/heads/feature refs/heads/main';

        return [
            // clone options,                          main ahead, branch ahead, after cloning, fetches?
            'complete'                                 => ['--branch feature', 5, 1, '', false],
            'complete, branch level with main'         => ['--branch feature', 0, 1, '', false],
            'complete, of a single branch'             => ['--single-branch --branch feature', 5, 1, '', true],
            'shallow, next to the common commit'       => [$shallow, 1, 1, '', true],
            'shallow, main a few commits ahead'        => [$shallow, 5, 1, '', true],
            'shallow, within the first step'           => [$shallow, 49, 48, '', true],
            'shallow, main beyond the first step'      => [$shallow, 51, 1, '', true],
            'shallow, branch beyond the first step'    => [$shallow, 1, 60, '', true],
            'shallow, both beyond the first step'      => [$shallow, 120, 130, '', true],
            'shallow, third step'                      => [$shallow, 400, 1, '', true],
            'shallow, branch in the third step'        => [$shallow, 1, 400, '', true],
            'shallow, main at the last commit fetched' => [$shallow, 1249, 1, '', true],
            'shallow, branch at the last commit fetched' => [$shallow, 1, 1249, '', true],
            'shallow, of every branch'                 => ['--no-single-branch ' . $shallow, 5, 1, '', true],
            'shallow, depth that already reaches it'   => ['--no-single-branch --depth=20 --branch feature', 5, 1, '', false],
            'shallow, detached HEAD'                   => [$shallow, 5, 1, 'git checkout --quiet --detach', true],
            'shallow, commit the remote has not seen'  => [$shallow, 60, 60, $asLocalCommit, true],
            'shallow, server that refuses commit ids'  => [$shallow, 5, 0, $oldServer, true],
            'no remote branch, local one (no remote)'  => [
                '--branch feature', 5, 1,
                'git branch main origin/main; git remote remove origin', false,
            ],
        ];
    }

    /**
     * @test
     * @dataProvider clonesWhereItIsNotFound
     */
    public function it_gives_up_without_an_error(
        string $cloneOptions,
        int $mainAhead,
        int $branchAhead,
        string $afterCloning,
        string $main,
        string $reason
    ): void {
        $this->remoteWith($mainAhead, $branchAhead);
        $this->cloneInto($cloneOptions);
        shell_exec("true; $afterCloning");

        $finder = new MergeBaseFinder();
        $this->assertNull($finder->find($main));
        // BUG-53: the run says why it falls back.
        $this->assertSame($reason, $finder->getFailure(), $this->diagnosis());
    }

    public function clonesWhereItIsNotFound(): array
    {
        $shallow = '--depth=1 --branch feature';

        $beyond = 'not in the last 1250 commits of each branch';

        return [
            // clone options, main ahead, branch ahead, after cloning, main branch, reason
            'main one commit beyond the last step'         => [$shallow, 1250, 1, '', 'main', $beyond],
            'main far beyond the last step'                => [$shallow, 1300, 1, '', 'main', $beyond],
            // An older git deepens every cut of the clone with each fetch: two
            // fetches a step would reach twice as far along the branch.
            'branch one commit beyond the last step'       => [$shallow, 5, 1250, '', 'main', $beyond],
            'branch far beyond the last step'              => [$shallow, 5, 1300, '', 'main', $beyond],
            'both beyond the last step'                    => [$shallow, 1300, 1300, '', 'main', $beyond],
            'the remote is not reachable'                  => [$shallow, 5, 1, 'mv ../origin ../moved', 'main', 'could not fetch main from origin'],
            'there is no remote'                           => [$shallow, 5, 1, 'git remote remove origin', 'main', 'could not fetch main from origin'],
            'the branch is not in the remote'              => [$shallow, 5, 1, '', 'ghost', 'could not fetch ghost from origin'],
            'the branch is not in the remote, complete'    => ['--branch feature', 5, 1, '', 'ghost', 'could not fetch ghost from origin'],
            'histories that share nothing'                 => [
                '--branch feature', 5, 1,
                'git checkout --quiet --orphan alone; git -c user.name=t -c user.email=t@t commit --quiet -m alone', 'main',
                'the branches share no history',
            ],
        ];
    }

    /** @test A complete clone has nothing to gain from a fetch, found or not. */
    public function it_does_not_fetch_when_a_complete_clone_shares_no_history(): void
    {
        $this->remoteWith(5, 1);
        $this->cloneInto('--branch feature');
        shell_exec('git checkout --quiet --orphan alone; git -c user.name=t -c user.email=t@t commit --quiet -m alone');

        (new MergeBaseFinder())->find('main');

        $this->assertFalse($this->somethingWasFetched());
    }

    /**
     * Git maintains the repository after a fetch, the recent ones in the
     * background, and the next fetch may find its locks taken. The one done by
     * hand does start it: the trace would show it.
     *
     * @test
     */
    public function its_fetches_start_no_maintenance(): void
    {
        $this->remoteWith(60, 1);
        $this->cloneInto('--depth=1 --branch feature');

        // Process takes the environment from here, not from putenv().
        $_ENV['GIT_TRACE2_EVENT'] = "$this->sandboxDir/finder.log";
        try {
            (new MergeBaseFinder())->find('main');
        } finally {
            unset($_ENV['GIT_TRACE2_EVENT']);
        }
        // In the foreground, so that it has ended when the trace is read.
        shell_exec("GIT_TRACE2_EVENT=$this->sandboxDir/by-hand.log git -c gc.autoDetach=false fetch --quiet origin main");

        $commands = $this->commandsOf("$this->sandboxDir/finder.log");
        $this->assertContains('fetch', $commands);
        $this->assertNotContains('fetch/maintenance', $commands);
        $this->assertContains('fetch/maintenance', $this->commandsOf("$this->sandboxDir/by-hand.log"));
    }

    /** @return string[] every git command in the trace, after the ones that started it */
    private function commandsOf(string $trace): array
    {
        $events = array_map(static function (string $event): array {
            return json_decode($event, true);
        }, file($trace));

        return array_column($events, 'hierarchy');
    }

    /** @test A remote that accepts the connection and never answers. */
    public function it_stops_waiting_for_a_remote_that_does_not_answer(): void
    {
        $this->remoteWith(5, 1);
        $this->cloneInto('--depth=1 --branch feature');
        shell_exec("git config remote.origin.uploadpack 'sleep 10 #'");

        $start = microtime(true);
        $finder = new MergeBaseFinder(1.0);
        $found = $finder->find('main');

        $this->assertNull($found);
        $this->assertSame('fetching from origin took more than 1s', $finder->getFailure());
        $this->assertLessThan(6.0, microtime(true) - $start);
    }

    /** @test */
    public function the_branch_diff_of_a_shallow_clone_holds_only_the_files_of_the_branch(): void
    {
        $this->remoteWith(5, 2);
        $this->cloneInto('--depth=1 --branch feature');

        $this->assertSame(['feature.php'], (new FileUtils())->getBranchDiffFiles('main'));
    }

    /** @test BUG-53: the phrase the run warns with, after "fast-branch: ". */
    public function the_branch_diff_says_why_it_failed(): void
    {
        $this->remoteWith(5, 1);
        $this->cloneInto('--depth=1 --branch feature');
        shell_exec('git remote remove origin');

        $fileUtils = new FileUtils();
        $this->assertNull($fileUtils->getBranchDiffFiles('main'));
        $this->assertSame(
            'no common ancestor with origin/main (could not fetch main from origin)',
            $fileUtils->getBranchDiffFailure('main')
        );
    }

    /**
     * A remote where `main` and `feature` left a common commit behind.
     *
     * @return string The common commit.
     */
    private function remoteWith(int $mainAhead, int $branchAhead): string
    {
        shell_exec('git init --quiet --bare origin');
        $stream = $this->commit('main', 1, 'base.php', null);
        $stream .= "reset refs/heads/feature\nfrom :1\n\n";
        $mark = 1;
        foreach (['main' => $mainAhead, 'feature' => $branchAhead] as $branch => $commits) {
            for ($number = 1; $number <= $commits; $number++) {
                $stream .= $this->commit($branch, ++$mark, "$branch.php", $number === 1 ? 1 : $mark - 1);
            }
        }
        file_put_contents('stream', $stream);
        shell_exec('git -C origin fast-import --quiet < stream 2>&1');

        return trim((string) shell_exec('git -C origin merge-base main feature'));
    }

    private function commit(string $branch, int $mark, string $file, ?int $parent): string
    {
        $content = (string) $mark;

        return "commit refs/heads/$branch\nmark :$mark\ncommitter t <t@t> " . (1700000000 + $mark) . " +0000\n"
            . "data 1\nm\n" . ($parent === null ? '' : "from :$parent\n")
            . "M 100644 inline $file\ndata " . strlen($content) . "\n$content\n\n";
    }

    /** Every fetch that reaches a remote leaves there what it brought. */
    /**
     * The state of the clone when the commit was not found, and what one more
     * step of fetching does to it: the fetch only fails on the runners' git.
     */
    private function diagnosis(): string
    {
        $commands = [
            'git version',
            'git rev-parse --is-shallow-repository',
            'git rev-list --count origin/main',
            'git rev-list --count HEAD',
            'git config --show-origin --list | grep -iE "graph|fetch|gc\\.|maintenance|protocol|feature|shallow|transfer"',
            'GIT_TRACE=1 git fetch --no-tags --deepen=200 origin +refs/heads/main:refs/remotes/origin/main',
            'git rev-list --count origin/main',
            'git merge-base origin/main HEAD',
        ];
        $report = '';
        foreach ($commands as $command) {
            $report .= "\n\$ $command\n" . shell_exec("$command 2>&1; echo \"(exit \$?)\"");
        }

        return $report;
    }

    private function somethingWasFetched(): bool
    {
        return is_file('.git/FETCH_HEAD') && filesize('.git/FETCH_HEAD') > 0;
    }

    private function cloneInto(string $options): void
    {
        shell_exec("git clone --quiet $options file://$this->sandboxDir/origin clone 2>&1");
        chdir("$this->sandboxDir/clone");
    }
}
