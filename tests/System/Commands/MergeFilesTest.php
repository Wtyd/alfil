<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Utils\Traits\MergeInProgressTrait;

/**
 * `merge-files` reaches every command that filters files, and the notice goes
 * to stderr.
 *
 * Factor table: tests/Integration/factors-merge-files.md.
 *
 * @group git
 */
class MergeFilesTest extends TestCase
{
    use MergeInProgressTrait;

    private const NOTICE = 'ℹ Merge in progress: 1 of 2 changed files come as they are';

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider invocations
     */
    public function each_command_reviews_what_the_merge_changes(array $arguments): void
    {
        $alfil = getcwd() . '/alfil';
        $this->mergeInProgress();

        $process = $this->alfil($alfil, $arguments);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(1, substr_count($process->getErrorOutput(), self::NOTICE), $process->getErrorOutput());
        $this->assertStringContainsString('src/conflict.php', $process->getOutput());
        $this->assertStringNotContainsString('src/theirs.php', $process->getOutput());
        $this->assertStringNotContainsString('Merge in progress', $process->getOutput());
    }

    /**
     * @test
     * @dataProvider invocations
     */
    public function each_command_reviews_the_whole_merge_when_configured(array $arguments): void
    {
        $alfil = getcwd() . '/alfil';
        $this->mergeInProgress('all');

        $process = $this->alfil($alfil, $arguments);

        $this->assertStringNotContainsString('Merge in progress', $process->getErrorOutput());
        $this->assertStringContainsString('src/conflict.php', $process->getOutput());
        $this->assertStringContainsString('src/theirs.php', $process->getOutput());
    }

    public function invocations(): array
    {
        return [
            'flow --fast'         => [['flow', 'qa', '--fast', '--format=json']],
            'flow --fast-dirty'   => [['flow', 'qa', '--fast-dirty', '--format=json']],
            'flow --fast-branch'  => [['flow', 'qa', '--fast-branch', '--format=json']],
            'flows --fast'        => [['flows', 'qa', '--fast', '--format=json']],
            'flows --fast-branch' => [['flows', 'qa', '--fast-branch', '--format=json']],
            'job --fast'          => [['job', 'seen', '--fast', '--format=json']],
            'job --fast-branch'   => [['job', 'seen', '--fast-branch', '--format=json']],
        ];
    }

    /**
     * There is no file to review, but something did change.
     *
     * @test
     * @dataProvider invocationsWithNoFile
     */
    public function a_merge_that_brings_every_file_as_it_is_runs_the_jobs_that_take_none(array $arguments, array $skipReasons): void
    {
        $alfil = getcwd() . '/alfil';
        $this->mergeInProgress('', false);

        $process = $this->alfil($alfil, array_merge($arguments, ['--format=json']));

        $jobs = json_decode($process->getOutput(), true)['jobs'] ?? [];
        $this->assertEquals($skipReasons, array_column($jobs, 'skipReason', 'name'), $process->getErrorOutput());
    }

    public function invocationsWithNoFile(): array
    {
        $both = ['seen' => 'no staged files match its paths', 'tests' => null];

        return [
            'flow --fast'         => [['flow', 'all', '--fast'], $both],
            'flow --fast-dirty'   => [['flow', 'all', '--fast-dirty'], $both],
            'flow --fast-branch'  => [['flow', 'all', '--fast-branch'], $both],
            'flows --fast'        => [['flows', 'all', '--fast'], $both],
            'job --fast'          => [['job', 'tests', '--fast'], ['tests' => null]],
            'job --fast · takes files' => [['job', 'seen', '--fast'], ['seen' => 'no staged files match its paths']],
        ];
    }

    /**
     * The conditions of a hook look at everything the merge brings, and its jobs
     * review what the merge changes.
     *
     * @test
     * @dataProvider hookConditions
     */
    public function a_hook_runs_for_what_the_merge_brings(string $mergeFiles, string $event, bool $runs): void
    {
        $alfil = getcwd() . '/alfil';
        $this->mergeInProgress($mergeFiles);

        $process = $this->alfil($alfil, ['hook:run', $event]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $assert = $runs ? 'assertStringNotContainsString' : 'assertStringContainsString';
        $this->$assert('skipped by execution conditions', $process->getOutput());
        // Without the option, whatever made it run, it never reviews what comes as it is.
        if ($mergeFiles === '') {
            $this->assertStringNotContainsString('files: src/theirs.php', $process->getOutput());
        }
    }

    public function hookConditions(): array
    {
        return [
            'had a conflict'       => ['', 'pre-commit', true],
            'comes as it is'       => ['', 'pre-push', true],
            'comes as it is · all' => ['all', 'pre-push', true],
            'not in the merge'     => ['', 'post-commit', false],
        ];
    }

    private function alfil(string $alfil, array $arguments): Process
    {
        $process = new Process(array_merge([PHP_BINARY, $alfil], $arguments));
        $process->run();
        return $process;
    }
}
