<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\MergeInProgressTrait;

/**
 * 4.2 — while a merge is being committed, the binary reviews what the merge
 * itself changes. Up to 4.1 it reviewed everything the other branch brought.
 *
 * @group release
 */
class MergeFilesReleaseTest extends ReleaseTestCase
{
    use MergeInProgressTrait;

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /** @test */
    public function phar_reviews_only_what_the_merge_changes(): void
    {
        $alfil = escapeshellarg((string) realpath($this->alfil));
        $this->mergeInProgress();

        $report = json_decode((string) shell_exec("$alfil flow qa --fast --format=json 2>stderr.txt"), true);

        $this->assertSame(['src/conflict.php'], $report['jobs'][0]['paths']);
        $this->assertStringContainsString('Merge in progress: 1 of 2', (string) file_get_contents('stderr.txt'));
    }

    /**
     * The hook sees the whole merge: git records it afterwards. Stopped there, it
     * is in progress, with nothing of its own. A rule that what it brings meets
     * does not let it in either.
     *
     * @test
     * @dataProvider rules
     */
    public function a_merge_that_the_tests_stopped_does_not_get_in_by_committing_it(array $condition, array $rule): void
    {
        $binary = (string) realpath($this->alfil);
        $this->setUpGitSandbox();
        $reference = [['flow' => 'qa', 'execution' => 'fast'] + $condition];
        file_put_contents('alfil.php', $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['command' => "'$binary'", 'pre-merge-commit' => $reference, 'pre-commit' => $reference])
            ->addV3Flow('qa', [['job' => 'tests'] + $rule])
            ->addV3Job('tests', 'custom', ['script' => 'echo run >> runs.log; exit 1'])
            ->buildPhp());
        exec('git switch --quiet -c theirs && echo theirs > theirs.php && git add theirs.php && git commit --quiet -m theirs'
            . " && git switch --quiet - && '$binary' hook 2>&1", $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        exec('git merge --no-ff --no-edit theirs 2>&1', $output, $merge);
        exec('git commit --no-edit 2>&1', $output, $commit);

        $this->assertSame([true, true], [$merge !== 0, $commit !== 0], implode("\n", $output));
        $this->assertSame("run\nrun\n", file_get_contents('runs.log'), implode("\n", $output));
        $this->assertSame('initial', trim((string) shell_exec('git log -1 --format=%s')));
    }

    public function rules(): array
    {
        return [
            'no rule'                     => [[], []],
            'only-files of the hook'      => [['only-files' => ['*.php']], []],
            'exclude-files of the hook'   => [['exclude-files' => ['docs/**']], []],
            'only-files of the entry'     => [[], ['only-files' => ['*.php']]],
            'exclude-files of the entry'  => [[], ['exclude-files' => ['docs/**']]],
        ];
    }
}
