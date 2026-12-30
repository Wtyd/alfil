<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\FileUtilsFake;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\HookConfiguration;
use Wtyd\Alfil\Configuration\HookRef;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Hooks\HookRunner;
use Wtyd\Alfil\Jobs\JobRegistry;

class HookRunnerTest extends UnitTestCase
{
    private FileUtilsFake $fileUtils;

    /** @var FlowPreparer&\PHPUnit\Framework\MockObject\MockObject */
    private $preparer;

    /** @var FlowExecutor&\PHPUnit\Framework\MockObject\MockObject */
    private $executor;

    private HookRunner $runner;

    protected function setUp(): void
    {
        $this->fileUtils = new FileUtilsFake();
        $this->preparer = $this->createMock(FlowPreparer::class);
        $this->executor = $this->createMock(FlowExecutor::class);
        $this->runner = new HookRunner($this->preparer, $this->executor, $this->fileUtils);
    }

    /**
     * @test
     * @dataProvider hookArgumentCases
     *
     * git hands the `commit-msg` hook exactly ONE argument: the path of the
     * message file. It travels to the inline job through the execution
     * context, and nothing asserted it — the hook arguments were never even
     * passed in this suite, so the index the guard reads was free to drift
     * off the only slot git ever fills.
     *
     * @param string[] $hookArgs
     */
    public function the_first_hook_argument_becomes_the_commit_message_file(
        array $hookArgs,
        ?string $expectedFile
    ): void {
        $captured = null;
        $this->preparer->method('prepareSingleJob')
            ->willReturnCallback(function ($jobConfig, $options, $context) use (&$captured) {
                $captured = $context;
                return $this->createMock(FlowPlan::class);
            });
        $this->executor->method('execute')->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $this->runner->run('pre-commit', $this->buildConfigWithJobRef('phpcs', [], []), $hookArgs);

        $this->assertNotNull($captured, 'the runner must reach the preparer');
        $this->assertSame($expectedFile, $captured->getCommitMessageFile());
    }

    /**
     * @return array<string, array{0: string[], 1: ?string}>
     */
    public function hookArgumentCases(): array
    {
        return [
            'the single argument git passes' => [['/tmp/COMMIT_EDITMSG'], '/tmp/COMMIT_EDITMSG'],
            'no arguments at all'            => [[], null],
            'an empty argument'              => [[''], null],
        ];
    }

    /** @test */
    public function only_files_without_exclude_files_works_as_before()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function only_files_skips_when_no_files_match()
    {
        $this->fileUtils->setModifiedfiles(['vendor/autoload.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], []);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function exclude_files_prevents_execution_when_all_matching_files_are_excluded()
    {
        $this->fileUtils->setModifiedfiles(['src/Runner.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], ['src/Runner.php']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function exclude_files_allows_execution_when_non_excluded_files_match()
    {
        $this->fileUtils->setModifiedfiles([
            'src/Runner.php',
            'src/User.php',
        ]);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], ['src/Runner.php']);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function exclude_files_without_only_files_excludes_from_all()
    {
        $this->fileUtils->setModifiedfiles(['vendor/autoload.php']);

        $config = $this->buildConfigWithJobRef('phpcs', [], ['vendor/*.php']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function exclude_files_without_only_files_allows_non_excluded()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', [], ['vendor/*.php']);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function exclude_prevails_over_include_for_same_pattern()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], ['src/*.php']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function doublestar_matches_files_in_nested_subdirectories()
    {
        $this->fileUtils->setModifiedfiles(['src/Models/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**/*.php'], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function doublestar_matches_deeply_nested_files()
    {
        $this->fileUtils->setModifiedfiles(['src/Tools/Process/Runner.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**/*.php'], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function doublestar_matches_direct_children()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**/*.php'], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function doublestar_alone_matches_everything_under_directory()
    {
        $this->fileUtils->setModifiedfiles(['src/Tools/Process/Runner.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**'], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function doublestar_does_not_match_outside_prefix()
    {
        $this->fileUtils->setModifiedfiles(['vendor/autoload.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**/*.php'], []);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function doublestar_works_in_exclude_files()
    {
        $this->fileUtils->setModifiedfiles([
            'src/Tools/Process/Runner.php',
            'src/Models/User.php',
        ]);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/**/*.php'], ['src/Tools/Process/**']);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function singlestar_still_does_not_cross_directories()
    {
        $this->fileUtils->setModifiedfiles(['src/Models/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', ['src/*.php'], []);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /**
     * The conditions decide over everything a merge in progress brings, also
     * what its jobs do not review because it comes as it is.
     *
     * @test
     * @dataProvider conditionsOverAMerge
     * @param string[] $own
     */
    public function the_conditions_look_at_everything_a_merge_brings(array $own, array $onlyFiles, array $excludeFiles, bool $runs): void
    {
        $this->fileUtils->setModifiedfiles($own);
        $this->fileUtils->setMergedFilesLeftOut(['src/theirs.php']);

        $this->executor->expects($runs ? $this->once() : $this->never())
            ->method('execute')
            ->willReturn(new FlowResult('tests', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $this->buildConfigWithJobRef('tests', $onlyFiles, $excludeFiles));

        $this->assertCount($runs ? 1 : 0, $results);
    }

    public function conditionsOverAMerge(): array
    {
        return [
            'nothing own · only-files, what comes as it is'    => [[], ['src/**'], [], true],
            'nothing own · only-files, nothing'                => [[], ['lib/**'], [], false],
            'nothing own · exclude-files, nothing'             => [[], [], ['docs/**'], true],
            'nothing own · exclude-files, what comes as it is' => [[], [], ['src/**'], false],
            'own · only-files, what comes as it is'            => [['README.md'], ['src/**'], [], true],
            'own · only-files, the own one'                    => [['README.md'], ['*.md'], [], true],
            'own · only-files, nothing'                        => [['README.md'], ['lib/**'], [], false],
            'own · exclude-files, the own one'                 => [['README.md'], [], ['*.md'], true],
            'own · exclude-files, both'                        => [['README.md'], [], ['*.md', 'src/**'], false],
        ];
    }

    /** @test */
    public function no_conditions_always_executes()
    {
        $this->fileUtils->setModifiedfiles(['anything.txt']);

        $config = $this->buildConfigWithJobRef('phpcs', [], []);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function exclude_on_skips_matching_branch()
    {
        $this->fileUtils->setCurrentBranch('GH-42');

        $config = $this->buildConfigWithBranchRef('phpcs', [], ['GH-*']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function exclude_on_allows_non_matching_branch()
    {
        $this->fileUtils->setCurrentBranch('main');

        $config = $this->buildConfigWithBranchRef('phpcs', [], ['GH-*']);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function exclude_on_prevails_over_only_on()
    {
        $this->fileUtils->setCurrentBranch('release/beta-1');

        $config = $this->buildConfigWithBranchRef('phpcs', ['release/*'], ['release/beta-*']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function only_on_with_exclude_on_allows_non_excluded()
    {
        $this->fileUtils->setCurrentBranch('release/v2.0');

        $config = $this->buildConfigWithBranchRef('phpcs', ['release/*'], ['release/beta-*']);

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /** @test */
    public function exclude_on_without_only_on_excludes_from_all()
    {
        $this->fileUtils->setCurrentBranch('temp/experiment');

        $config = $this->buildConfigWithBranchRef('phpcs', [], ['temp/*']);

        $this->executor->expects($this->never())->method('execute');

        $results = $this->runner->run('pre-commit', $config);

        $this->assertEmpty($results);
    }

    /** @test */
    public function pre_commit_no_longer_forces_fast_mode()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $config = $this->buildConfigWithJobRef('phpcs', [], []);

        // Expect executor to be called — the plan's context should NOT have isFastMode()=true
        // (unless the config explicitly sets execution mode)
        $this->executor->expects($this->once())
            ->method('execute')
            ->with($this->callback(function ($plan) {
                $context = $plan->getContext();
                // Context should exist (for lazy file loading) but NOT be in forced fast mode
                return $context === null || !$context->isFastMode();
            }))
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $this->runner->run('pre-commit', $config);
    }

    /** @test */
    public function non_pre_commit_events_also_work_without_forced_mode()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        // Build config with pre-push event
        $ref = new HookRef('phpcs', [], [], []);
        $hookConfig = new HookConfiguration(['pre-push' => [$ref]]);
        $jobConfig = new JobConfiguration('phpcs', 'phpcs', []);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            ['phpcs' => $jobConfig],
            [],
            $hookConfig,
            new ValidationResult()
        );

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $results = $this->runner->run('pre-push', $config);

        $this->assertCount(1, $results);
    }

    /**
     * BUG-38: a hook that points straight at a job goes through
     * prepareSingleJob(). In fast mode the job must be skipped when the staged
     * set is empty or misses its paths, not run over its original paths.
     *
     * @test
     * @dataProvider fastJobRefCases
     *
     * @param string[] $staged
     * @param string[] $matching
     * @param string[] $expectedJobPaths
     * @param string[] $expectedSkipped
     */
    public function hook_pointing_at_a_job_honours_fast_mode_skips(
        array $staged,
        array $matching,
        array $expectedJobPaths,
        array $expectedSkipped
    ): void {
        $this->fileUtils->setModifiedfiles($staged);
        $this->fileUtils->setFilesThatShouldBeFoundInDirectories($matching);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            ['phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']])],
            [],
            new HookConfiguration(['pre-commit' => [new HookRef('phpstan_src', [], [], [], [], 'fast')]]),
            new ValidationResult()
        );
        $captured = null;
        $this->executor->method('execute')
            ->willReturnCallback(function (FlowPlan $plan) use (&$captured) {
                $captured = $plan;
                return new FlowResult('phpstan_src', [], '0.00s');
            });
        $runner = new HookRunner(new FlowPreparer(new JobRegistry()), $this->executor, $this->fileUtils);

        $runner->run('pre-commit', $config);

        $this->assertNotNull($captured, 'the runner must reach the executor');
        $jobPaths = array_map(static fn($job) => $job->getConfiguredPaths(), $captured->getJobs());
        $this->assertSame($expectedJobPaths, $jobPaths);
        $reasons = array_map(static fn(array $info): string => $info['reason'], $captured->getSkippedJobs());
        $this->assertSame($expectedSkipped, $reasons);
    }

    /**
     * @return array<string, array{0: string[], 1: string[], 2: array<int, string[]>, 3: array<string, string>}>
     */
    public function fastJobRefCases(): array
    {
        return [
            'empty staged set'           => [[], [], [], ['phpstan_src' => 'no changes to validate']],
            'staged set misses paths'    => [['docs/readme.md'], [], [], ['phpstan_src' => 'no staged files match its paths']],
            'staged set matches paths'   => [['src/Foo.php', 'docs/readme.md'], ['src/Foo.php'], [['src/Foo.php']], []],
        ];
    }

    /**
     * @param string[] $onlyFiles
     * @param string[] $excludeFiles
     */
    private function buildConfigWithJobRef(string $jobName, array $onlyFiles, array $excludeFiles): ConfigurationResult
    {
        $ref = new HookRef($jobName, [], $onlyFiles, $excludeFiles);

        return $this->buildConfig($jobName, $ref);
    }

    /**
     * @param string[] $onlyOn
     * @param string[] $excludeOn
     */
    private function buildConfigWithBranchRef(string $jobName, array $onlyOn, array $excludeOn): ConfigurationResult
    {
        $ref = new HookRef($jobName, $onlyOn, [], [], $excludeOn);

        return $this->buildConfig($jobName, $ref);
    }

    private function buildConfig(string $jobName, HookRef $ref): ConfigurationResult
    {
        $hookConfig = new HookConfiguration(['pre-commit' => [$ref]]);

        $jobConfig = new JobConfiguration($jobName, 'phpcs', []);

        return new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [$jobName => $jobConfig],
            [],
            $hookConfig,
            new ValidationResult()
        );
    }

    /** @test */
    public function run_executes_all_refs_configured_for_event_returning_one_result_per_ref()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        $refs = [
            new HookRef('phpcs', [], [], []),
            new HookRef('phpstan', [], [], []),
        ];
        $hookConfig = new HookConfiguration(['pre-commit' => $refs]);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [
                'phpcs'   => new JobConfiguration('phpcs', 'phpcs', []),
                'phpstan' => new JobConfiguration('phpstan', 'phpstan', []),
            ],
            [],
            $hookConfig,
            new ValidationResult()
        );

        $this->executor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                new FlowResult('phpcs', [], '0.00s'),
                new FlowResult('phpstan', [], '0.00s')
            );

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(2, $results);
    }

    /** @test */
    public function run_continues_to_next_ref_after_one_is_skipped_by_conditions()
    {
        $this->fileUtils->setModifiedfiles(['src/User.php']);
        $this->fileUtils->setCurrentBranch('main');

        $skippedRef = new HookRef('phpcs', [], [], [], ['main']); // excluded by current branch
        $executedRef = new HookRef('phpstan', [], [], []);
        $hookConfig = new HookConfiguration(['pre-commit' => [$skippedRef, $executedRef]]);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [
                'phpcs'   => new JobConfiguration('phpcs', 'phpcs', []),
                'phpstan' => new JobConfiguration('phpstan', 'phpstan', []),
            ],
            [],
            $hookConfig,
            new ValidationResult()
        );

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpstan', [], '0.00s'));

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
    }

    /**
     * @test
     * @dataProvider severalRefs
     *
     * A ref that fails does not stop the ones after it, and it is not
     * forgotten when they pass.
     *
     * @param array<string, bool|null> $refs target => whether it passes; null, its conditions do not hold
     * @param string[] $expectedRun
     */
    public function run_event_runs_every_ref_in_order_and_fails_when_any_of_them_does(
        array $refs,
        array $expectedRun,
        int $expectedExitCode
    ): void {
        $this->fileUtils->setCurrentBranch('develop');
        $hookRefs = [];
        foreach ($refs as $target => $passes) {
            $hookRefs[] = new HookRef($target, $passes === null ? ['main'] : []);
        }
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            ['lint' => new JobConfiguration('lint', 'phpcs', [])],
            ['style' => new FlowConfiguration('style', ['lint']), 'tests' => new FlowConfiguration('tests', ['lint'])],
            new HookConfiguration(['pre-commit' => $hookRefs]),
            new ValidationResult()
        );
        $run = [];
        $this->executor->method('execute')
            ->willReturnCallback(function (FlowPlan $plan) use ($refs, &$run) {
                $run[] = $name = $plan->getFlowName();
                return new FlowResult($name, [new JobResult('lint', $refs[$name], '', '0ms')], '0.00s');
            });
        $this->preparer = new FlowPreparer(new JobRegistry());

        $exitCode = $this->runnerParsing($config)->runEvent('pre-commit', 'githooks.php', new BufferedOutput());

        $this->assertSame([$expectedRun, $expectedExitCode], [$run, $exitCode]);
    }

    /**
     * `style` and `tests` are flows; `lint` is a job.
     *
     * @return array<string, array{0: array<string, bool|null>, 1: string[], 2: int}>
     */
    public function severalRefs(): array
    {
        return [
            'all pass'                         => [['style' => true, 'lint' => true, 'tests' => true], ['style', 'lint', 'tests'], 0],
            'the first fails'                  => [['style' => false, 'lint' => true], ['style', 'lint'], 1],
            'the one in the middle fails'      => [['style' => true, 'lint' => false, 'tests' => true], ['style', 'lint', 'tests'], 1],
            'the last fails'                   => [['lint' => true, 'tests' => false], ['lint', 'tests'], 1],
            'one is skipped, a later one fails' => [['style' => null, 'lint' => false], ['lint'], 1],
            'one fails, a later one is skipped' => [['lint' => false, 'tests' => null], ['lint'], 1],
        ];
    }

    /** @test */
    public function run_propagates_flow_result_when_ref_targets_a_flow()
    {
        $flowConfig = new \Wtyd\Alfil\Configuration\FlowConfiguration('qa', ['phpcs'], null);
        $ref = new HookRef('qa', [], [], []);
        $hookConfig = new HookConfiguration(['pre-commit' => [$ref]]);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            ['phpcs' => new JobConfiguration('phpcs', 'phpcs', [])],
            ['qa' => $flowConfig],
            $hookConfig,
            new ValidationResult()
        );

        $expected = new FlowResult('qa', [], '0.00s');
        $this->executor->expects($this->once())->method('execute')->willReturn($expected);

        $results = $this->runner->run('pre-commit', $config);

        $this->assertCount(1, $results);
        $this->assertSame($expected, $results[0]);
    }

    /** @test */
    public function run_adds_warning_when_all_refs_skipped_by_conditions()
    {
        $this->fileUtils->setCurrentBranch('main');

        $config = $this->buildConfigWithBranchRef('phpcs', [], ['main']);
        $this->executor->expects($this->never())->method('execute');

        $this->runner->run('pre-commit', $config);

        $warnings = $config->getValidation()->getWarnings();
        $this->assertNotEmpty($warnings, 'expected a warning when all refs are skipped by conditions');
    }

    /** @test */
    public function run_does_not_add_warning_when_event_has_no_refs_configured()
    {
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [],
            [],
            new HookConfiguration([]),
            new ValidationResult()
        );

        $this->runner->run('pre-commit', $config);

        $this->assertSame([], $config->getValidation()->getWarnings());
    }

    /**
     * @test
     * Kills HookRunner:76 LogicalAnd→Or: the "all refs skipped by conditions"
     * warning must only appear when NO ref produced a result AND at least one
     * was skipped. When one ref executes and another is skipped, the mutant
     * `||` would falsely claim "all skipped".
     */
    public function run_does_not_warn_when_only_some_refs_skipped_by_conditions()
    {
        $this->fileUtils->setCurrentBranch('develop');
        $this->fileUtils->setModifiedfiles(['src/User.php']);

        // First ref: no conditions → executes.
        // Second ref: only-on=main → skipped on develop.
        $refs = [
            new HookRef('phpcs', [], [], []),
            new HookRef('phpstan', ['main'], [], []),
        ];
        $hookConfig = new HookConfiguration(['pre-commit' => $refs]);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [
                'phpcs'   => new JobConfiguration('phpcs', 'phpcs', []),
                'phpstan' => new JobConfiguration('phpstan', 'phpstan', []),
            ],
            [],
            $hookConfig,
            new ValidationResult()
        );

        $this->executor->expects($this->once())
            ->method('execute')
            ->willReturn(new FlowResult('phpcs', [], '0.00s'));

        $this->runner->run('pre-commit', $config);

        $this->assertSame(
            [],
            $config->getValidation()->getWarnings(),
            'no warning should appear when at least one ref executed successfully'
        );
    }

    /**
     * @test
     * Kills HookRunner:76 GreaterThan→Eq (`> 0` vs `>= 0`): when no ref is
     * skipped by conditions but all fail to resolve (unknown target), the
     * mutant `>= 0` would warn falsely since `skipped === 0` satisfies it.
     */
    public function run_does_not_warn_when_results_empty_without_any_skip_by_conditions()
    {
        // Ref with no conditions (passes shouldExecute) pointing to a
        // non-existent target → executeRef returns null → results empty,
        // skippedByConditions stays at 0.
        $ref = new HookRef('nonexistent_target', [], [], []);
        $hookConfig = new HookConfiguration(['pre-commit' => [$ref]]);
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [],
            [],
            $hookConfig,
            new ValidationResult()
        );

        $this->executor->expects($this->never())->method('execute');

        $this->runner->run('pre-commit', $config);

        $this->assertSame(
            [],
            $config->getValidation()->getWarnings(),
            'no warning should appear when nothing was skipped by conditions'
        );
    }

    /**
     * runEvent() with an invalid config must EMIT every validation error, not
     * just exit 1 — a hook failing silently leaves the user with no clue.
     * Kills the escaped Foreach_ mutant at HookRunner:84 (the loop emitting
     * the errors emptied out while the exit code stayed 1).
     *
     * @test
     */
    public function run_event_emits_every_config_error_before_failing()
    {
        $validation = new ValidationResult();
        $validation->addError("Job 'a': 'processes' must be a positive integer.");
        $validation->addError("Job 'b': unknown type 'nope'.");
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [],
            [],
            null,
            $validation
        );

        $parser = $this->createMock(ConfigurationParser::class);
        $parser->method('parse')->willReturn($config);
        $runner = new HookRunner($this->preparer, $this->executor, $this->fileUtils, null, $parser);

        $output = new BufferedOutput();
        $exitCode = $runner->runEvent('pre-commit', 'githooks.php', $output);

        $this->assertSame(1, $exitCode);
        $emitted = $output->fetch();
        $this->assertStringContainsString("Job 'a': 'processes' must be a positive integer.", $emitted);
        $this->assertStringContainsString("Job 'b': unknown type 'nope'.", $emitted);
    }

    /** @test A config without `hooks` says so and stops there: nothing else is run or printed. */
    public function run_event_without_hooks_section_reports_it_and_runs_nothing()
    {
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            [],
            [],
            null,
            new ValidationResult()
        );
        $output = new BufferedOutput();

        $exitCode = $this->runnerParsing($config)->runEvent('pre-commit', 'githooks.php', $output);

        $this->assertSame(
            [0, "No 'hooks' section found in configuration. Nothing to run." . PHP_EOL],
            [$exitCode, $output->fetch()]
        );
    }

    /**
     * @test An event with nothing configured is reported as such, even when the
     *       config carries warnings unrelated to execution conditions.
     */
    public function run_event_with_no_refs_ignores_warnings_unrelated_to_conditions()
    {
        $config = $this->buildConfigWithJobRef('phpcs_src', [], []);
        $config->getValidation()->addWarning("Job 'phpcs_src': key 'foo' is unknown.");
        $output = new BufferedOutput();

        $exitCode = $this->runnerParsing($config)->runEvent('post-merge', 'githooks.php', $output);

        $this->assertSame(
            [0, "No flows or jobs configured for event 'post-merge'." . PHP_EOL],
            [$exitCode, $output->fetch()]
        );
    }

    /**
     * @test When every ref of the event is filtered out by its conditions, the
     *       hook says exactly that instead of claiming nothing is configured.
     */
    public function run_event_reports_that_every_ref_was_skipped_by_its_conditions()
    {
        $this->fileUtils->setCurrentBranch('main');
        $config = $this->buildConfigWithBranchRef('phpcs', [], ['main']);
        $this->executor->expects($this->never())->method('execute');
        $output = new BufferedOutput();

        $exitCode = $this->runnerParsing($config)->runEvent('pre-commit', 'githooks.php', $output);

        $this->assertSame(
            [
                0,
                "All hook refs for event 'pre-commit' were skipped by execution conditions"
                    . " (only-on, exclude-on, only-files, exclude-files)." . PHP_EOL,
            ],
            [$exitCode, $output->fetch()]
        );
    }

    /**
     * A hook says it as `flow` and `job` do: once per run and on stderr, with
     * the reason. Factors: what the hook runs × its mode × the diff × the fallback.
     *
     * @test
     * @dataProvider fallenFastBranch
     *
     * @param HookRef[] $refs
     * @param string[]|null $branchDiff null when it cannot be computed
     */
    public function run_event_says_that_fast_branch_fell_back(
        array $refs,
        ?array $branchDiff,
        string $fallback,
        string $expected
    ): void {
        $this->fileUtils->setDetectedMainBranch('main');
        $this->fileUtils->setBranchDiffFiles($branchDiff);
        $validation = new ValidationResult();
        $validation->addWarning("Job 'phpstan_src': key 'foo' is unknown.");
        $config = new ConfigurationResult(
            'alfil.php',
            OptionsConfiguration::fromArray(['fast-branch-fallback' => $fallback], new ValidationResult()),
            ['phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']])],
            ['qa' => new FlowConfiguration('qa', ['phpstan_src'])],
            new HookConfiguration(['pre-push' => $refs]),
            $validation
        );
        $parser = $this->createMock(ConfigurationParser::class);
        $parser->method('parse')->willReturn($config);
        $this->executor->method('execute')->willReturn(new FlowResult('any', [], '0.00s'));
        $preparer = new FlowPreparer(new JobRegistry());
        $output = new BufferedOutput();

        (new HookRunner($preparer, $this->executor, $this->fileUtils, null, $parser))
            ->runEvent('pre-push', 'alfil.php', $output);

        $this->assertSame($expected, $output->fetch());
    }

    /** @return array<string, array{0: HookRef[], 1: string[]|null, 2: string, 3: string}> */
    public function fallenFastBranch(): array
    {
        $ref = static fn(string $target, string $mode): HookRef => new HookRef($target, [], [], [], [], $mode);
        $flow = $ref('qa', 'fast-branch');
        $job = $ref('phpstan_src', 'fast-branch');
        $says = 'Warning: fast-branch: no common ancestor with origin/main. Running %s.' . PHP_EOL;

        return [
            'a flow'                             => [[$flow], null, 'full', sprintf($says, 'full')],
            'a job'                              => [[$job], null, 'full', sprintf($says, 'full')],
            'both: once'                         => [[$flow, $job], null, 'full', sprintf($says, 'full')],
            'nothing staged and fallback fast'   => [[$flow], null, 'fast', sprintf($says, 'fast')],
            'the diff can be computed'           => [[$flow, $job], [], 'full', ''],
            'another mode'                       => [[$ref('qa', 'fast'), $ref('phpstan_src', 'full')], null, 'full', ''],
        ];
    }

    /**
     * @test
     * @dataProvider mainBranchCases
     *
     * The branch that fast-branch diffs against is the one of the config; the
     * one detected in the repository is used only when the config names none.
     *
     * @param string[] $expectedDiffedAgainst
     */
    public function the_configured_main_branch_wins_over_the_detected_one(
        ?string $configured,
        ?string $detected,
        array $expectedDiffedAgainst
    ): void {
        $fileUtils = new class extends FileUtilsFake {
            /** @var string[] */
            public array $diffedAgainst = [];

            public function getBranchDiffFiles(string $mainBranch): ?array
            {
                $this->diffedAgainst[] = $mainBranch;
                return [];
            }
        };
        $fileUtils->setDetectedMainBranch($detected);
        $captured = null;
        $this->preparer->method('prepareSingleJob')
            ->willReturnCallback(function ($jobConfig, $options, $context) use (&$captured) {
                $captured = $context;
                return $this->createMock(FlowPlan::class);
            });
        $this->executor->method('execute')->willReturn(new FlowResult('phpcs', [], '0.00s'));
        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(false, 1, $configured),
            ['phpcs' => new JobConfiguration('phpcs', 'phpcs', [])],
            [],
            new HookConfiguration(['pre-commit' => [new HookRef('phpcs')]]),
            new ValidationResult()
        );

        (new HookRunner($this->preparer, $this->executor, $fileUtils))->run('pre-commit', $config);

        $this->assertNotNull($captured, 'the runner must reach the preparer');
        $captured->getEffectiveSet(ExecutionMode::FAST_BRANCH);
        $this->assertSame($expectedDiffedAgainst, $fileUtils->diffedAgainst);
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: string[]}> */
    public function mainBranchCases(): array
    {
        return [
            'configured and detected: the config wins' => ['develop', 'main', ['develop']],
            'only detected'                            => [null, 'main', ['main']],
            'only configured'                          => ['develop', null, ['develop']],
            'neither: no diff is asked for'            => [null, null, []],
        ];
    }

    private function runnerParsing(ConfigurationResult $config): HookRunner
    {
        $parser = $this->createMock(ConfigurationParser::class);
        $parser->method('parse')->willReturn($config);

        return new HookRunner($this->preparer, $this->executor, $this->fileUtils, null, $parser);
    }
}
