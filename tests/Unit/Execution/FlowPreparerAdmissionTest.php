<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\FileUtilsFake;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\JobRef;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * FEAT-1 · Groups B + C — admission by only-files / exclude-files at flow entry.
 *
 * The skip is binary (run vs skip) and decoupled from path filtering. It is
 * evaluated BEFORE the accelerable check, so all job types (accelerable,
 * non-accelerable, custom) honour the rule.
 */
class FlowPreparerAdmissionTest extends UnitTestCase
{
    private FlowPreparer $preparer;

    protected function setUp(): void
    {
        $this->preparer = new FlowPreparer(new JobRegistry());
    }

    /** @test */
    public function B1_full_mode_treats_admission_rules_as_noop(): void
    {
        $context = $this->fastContextWithStaged(['docs/X.md']);
        $plan = $this->prepareFlowWithOnlyFiles('phpstan', ['src/A/**'], ExecutionMode::FULL, $context);

        $this->assertCount(1, $plan->getJobs(), 'full mode must not apply admission rules');
        $this->assertEmpty($plan->getSkippedJobs());
    }

    /** @test */
    public function B3_fast_mode_admits_job_when_set_matches_only_files(): void
    {
        $context = $this->fastContextWithStaged(['src/A/User.php']);
        $plan = $this->prepareFlowWithOnlyFiles('phpstan', ['src/A/**'], ExecutionMode::FAST, $context);

        $this->assertCount(1, $plan->getJobs());
        $this->assertEmpty($plan->getSkippedJobs());
    }

    /** @test */
    public function B4_fast_mode_skips_job_when_set_does_not_match_only_files(): void
    {
        $context = $this->fastContextWithStaged(['src/B/Other.php']);
        $plan = $this->prepareFlowWithOnlyFiles('phpstan', ['src/A/**'], ExecutionMode::FAST, $context);

        $this->assertCount(0, $plan->getJobs());
        $skipped = $plan->getSkippedJobs();
        $this->assertArrayHasKey('phpstan', $skipped);
        $this->assertSame('no files in the change set match its only-files rule', $skipped['phpstan']['reason']);
    }

    /**
     * Each entry admits one of the three files that are changed, and each mode
     * looks at others: the ones that run tell which files the rule was checked
     * against, and what they get, that the rule narrows nothing.
     *
     * @test
     * @dataProvider modesAndWhoDeclaresThem
     * @param array<string, string|null> $declared cli, job and flow
     * @param array{0: string[], 1: string[]|null, 2: string[]|null} $changed staged, in the branch and in the working tree
     * @param array<string, string[]|string> $expected the files each job gets, or why it is skipped
     */
    public function B5_the_rule_is_checked_against_the_files_of_the_mode_the_job_runs_in(
        array $declared,
        array $changed,
        array $expected
    ): void {
        [$staged, $branch, $workingTree] = $changed;
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles($staged);
        $fileUtils->setBranchDiffFiles($branch);
        $fileUtils->setWorktreeDiffFiles($workingTree);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/A/Staged.php', 'src/B/Branch.php', 'src/C/Dirty.php']);

        $job = ['paths' => ['src']] + ($declared['job'] === null ? [] : ['execution' => $declared['job']]);
        $jobs = $jobRefs = [];
        foreach (['staged' => 'src/A/**', 'branch' => 'src/B/**', 'dirty' => 'src/C/**'] as $name => $onlyFiles) {
            $jobs[$name] = new JobConfiguration($name, 'phpstan', $job);
            $jobRefs[] = new JobRef($name, [$onlyFiles]);
        }
        $flow = new FlowConfiguration('qa', array_keys($jobs), null, $declared['flow'], null, $jobRefs);
        $context = ExecutionContext::create($fileUtils, 'master');

        $plan = $this->preparer->prepare($flow, $this->makeConfig($jobs, $flow), $context, [], [], $declared['cli']);

        $outcome = array_map(static fn(array $skip): string => $skip['reason'], $plan->getSkippedJobs());
        foreach ($plan->getJobs() as $admitted) {
            $outcome[$admitted->getName()] = $admitted->getConfiguredPaths();
        }
        ksort($outcome);
        $this->assertSame($expected, $outcome);
    }

    /** factors-entry-rules.md §1 */
    public function modesAndWhoDeclaresThem(): array
    {
        $changed = [['src/A/Staged.php'], ['src/B/Branch.php'], ['src/C/Dirty.php']];
        $ofTheBranch = ['src/B/Branch.php', 'src/A/Staged.php'];
        $noMatch = 'no files in the change set match its only-files rule';
        $whole = ['branch' => ['src'], 'dirty' => ['src'], 'staged' => ['src']];
        $table = [
            'full'        => ['full', $changed, $whole],
            'fast'        => ['fast', $changed, ['branch' => $noMatch, 'dirty' => $noMatch, 'staged' => ['src/A/Staged.php']]],
            'fast-branch' => ['fast-branch', $changed, ['branch' => $ofTheBranch, 'dirty' => $noMatch, 'staged' => $ofTheBranch]],
            'fast-dirty'  => ['fast-dirty', $changed, ['branch' => $noMatch, 'dirty' => ['src/C/Dirty.php'], 'staged' => $noMatch]],
            'fast-branch that falls back to full' => ['fast-branch', [['src/A/Staged.php'], null, null], $whole],
        ];

        $cases = [];
        foreach ($table as $name => [$mode, $files, $expected]) {
            foreach (['cli', 'job', 'flow'] as $level) {
                $declared = [$level => $mode] + ['cli' => null, 'job' => null, 'flow' => null];
                $cases["$name, declared by: $level"] = [$declared, $files, $expected];
            }
        }

        $byCli = static fn(string $mode): array => ['cli' => $mode, 'job' => null, 'flow' => null];
        $nothing = array_fill_keys(['branch', 'dirty', 'staged'], 'no changes to validate');

        return $cases + [
            'fast, nothing changed'        => [$byCli('fast'), [[], null, null], $nothing],
            'fast-branch, nothing changed' => [$byCli('fast-branch'), [[], [], null], $nothing],
            'fast-dirty, no repository'    => [$byCli('fast-dirty'), [[], null, null], $nothing],
        ];
    }

    /** @test */
    public function B6_fast_mode_admits_job_when_some_files_outside_exclude_pattern(): void
    {
        $context = $this->fastContextWithStaged(['src/Foo.php']);
        $plan = $this->prepareFlowWithExcludeFiles('phpstan', ['vendor/**'], ExecutionMode::FAST, $context);

        $this->assertCount(1, $plan->getJobs());
    }

    /** @test */
    public function B7_fast_mode_skips_job_when_all_files_match_exclude_pattern(): void
    {
        $context = $this->fastContextWithStaged(['vendor/lib/X.php', 'vendor/lib/Y.php']);
        $plan = $this->prepareFlowWithExcludeFiles('phpstan', ['vendor/**'], ExecutionMode::FAST, $context);

        $this->assertCount(0, $plan->getJobs());
        $skipped = $plan->getSkippedJobs();
        $this->assertArrayHasKey('phpstan', $skipped);
        $this->assertSame(
            'every file in the change set is filtered by its exclude-files rule',
            $skipped['phpstan']['reason']
        );
    }

    /** @test */
    public function B8_only_files_matches_but_exclude_files_does_not_kill_all_admits_job(): void
    {
        $context = $this->fastContextWithStaged(['src/A.php', 'src/vendor/B.php']);
        $plan = $this->prepareFlowWithBothRules(
            'phpstan',
            ['src/**'],
            ['src/vendor/**'],
            ExecutionMode::FAST,
            $context
        );

        // src/A.php matches only-files AND is NOT in exclude-files → admits the job
        $this->assertCount(1, $plan->getJobs());
    }

    /**
     * @test
     * @dataProvider changesNoFileOfWhichMeetsBothRules
     * @param string[] $excludeFiles
     * @param string[] $changed
     */
    public function B9_only_files_and_exclude_files_kill_everything_skips_job(array $excludeFiles, array $changed): void
    {
        $context = $this->fastContextWithStaged($changed);
        $plan = $this->prepareFlowWithBothRules(
            'phpstan',
            ['src/**'],
            $excludeFiles,
            ExecutionMode::FAST,
            $context
        );

        $this->assertCount(0, $plan->getJobs());
        $this->assertSame(
            'no files in the change set survive its only-files / exclude-files rules',
            $plan->getSkippedJobs()['phpstan']['reason']
        );
    }

    /**
     * @return array<string, array{0: string[], 1: string[]}>
     */
    public function changesNoFileOfWhichMeetsBothRules(): array
    {
        return [
            'exclude-files covers what only-files admits' => [['src/**'], ['src/A.php']],
            'each file meets one of them'                 => [['src/vendor/**'], ['src/vendor/B.php', 'docs/X.md']],
        ];
    }

    /** @test */
    public function C2_non_accelerable_job_is_skipped_by_admission_rules_just_like_accelerable(): void
    {
        // phpunit is non-accelerable but admission rules still apply (orthogonal to type)
        $context = $this->fastContextWithStaged(['src/A.php']);
        $plan = $this->prepareFlowWithOnlyFiles('phpunit', ['tests/**'], ExecutionMode::FAST, $context, 'phpunit', ['tests']);

        $this->assertCount(0, $plan->getJobs());
        $skipped = $plan->getSkippedJobs();
        $this->assertArrayHasKey('phpunit', $skipped);
    }

    /**
     * A merge in progress that brings every file as it is leaves the set empty, and
     * something did change. The rules look at that set, as those of a hook do.
     *
     * @test
     * @dataProvider rulesOverAMerge
     */
    public function the_files_a_merge_brings_as_they_are_admit_no_job(?array $onlyFiles, ?array $excludeFiles, array $skipReasons): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setMergedFilesLeftOut();
        $context = ExecutionContext::forFastMode($fileUtils);

        $plan = $this->prepareFlowWithRules('tests', $onlyFiles, $excludeFiles, ExecutionMode::FAST, $context, 'phpunit', []);

        $this->assertSame($skipReasons, array_column($plan->getSkippedJobs(), 'reason'));
        $this->assertCount(1 - count($skipReasons), $plan->getJobs());
    }

    public function rulesOverAMerge(): array
    {
        return [
            'no rule'       => [null, null, []],
            'only-files'    => [['src/**'], null, ['no files in the change set match its only-files rule']],
            'exclude-files' => [null, ['docs/**'], ['every file in the change set is filtered by its exclude-files rule']],
        ];
    }

    /** @test */
    public function entry_without_admission_rules_runs_as_before(): void
    {
        // String entry (A1) and object without rules (A2) must keep the prior behaviour.
        $context = $this->fastContextWithStaged(['src/A.php']);
        $jobConfig = new JobConfiguration('phpstan', 'phpstan', ['paths' => ['src']]);
        $flow = new FlowConfiguration(
            'qa',
            ['phpstan'],
            null,
            null,
            null,
            [JobRef::fromString('phpstan')]
        );
        $config = $this->makeConfig(['phpstan' => $jobConfig], $flow);

        $plan = $this->preparer->prepare($flow, $config, $context, [], [], ExecutionMode::FAST);

        $this->assertCount(1, $plan->getJobs());
    }

    /**
     * Infection mutant on FlowPreparer:96 (Continue_ → Break_): a flow with
     * several entries where the first is admission-skipped must keep iterating
     * to admit the rest. With `break` the second entry would never enter the
     * plan, silently dropped. All previous tests use a single entry and miss
     * this contract.
     *
     * @test
     */
    public function admission_skip_of_first_entry_does_not_stop_iteration_for_following_entries(): void
    {
        // Staged file is in src/B, so:
        //   - entry 1 (only-files src/A/**) → admission-skipped
        //   - entry 2 (only-files src/B/**) → admitted
        $context = $this->fastContextWithStaged(['src/B/Two.php']);

        $jobs = [
            'lint_a' => new JobConfiguration('lint_a', 'phpstan', ['paths' => ['src']]),
            'lint_b' => new JobConfiguration('lint_b', 'phpstan', ['paths' => ['src']]),
        ];
        $jobRefs = [
            new JobRef('lint_a', ['src/A/**'], null),
            new JobRef('lint_b', ['src/B/**'], null),
        ];
        $flow = new FlowConfiguration('qa', ['lint_a', 'lint_b'], null, null, null, $jobRefs);
        $config = $this->makeConfig($jobs, $flow);

        $plan = $this->preparer->prepare($flow, $config, $context, [], [], ExecutionMode::FAST);

        $skipped = $plan->getSkippedJobs();
        $this->assertArrayHasKey('lint_a', $skipped, 'lint_a must be admission-skipped (only-files src/A/** ≠ staged src/B/Two.php)');

        $admittedJobs = $plan->getJobs();
        $this->assertCount(
            1,
            $admittedJobs,
            'lint_b must reach the plan despite lint_a being admission-skipped — Continue→Break would drop it silently.'
        );
        $this->assertSame('lint_b', $admittedJobs[0]->getName());
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function fastContextWithStaged(array $stagedFiles): ExecutionContext
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles($stagedFiles);
        // FlowPreparer also calls directoryContainsFile() once the job is admitted
        // and accelerable; declare everything matchable so paths filtering does not
        // skip the job for an unrelated reason.
        $fileUtils->setFilesThatShouldBeFoundInDirectories($stagedFiles);
        return ExecutionContext::forFastMode($fileUtils);
    }

    private function prepareFlowWithOnlyFiles(
        string $jobName,
        array $onlyFiles,
        string $mode,
        ExecutionContext $context,
        string $type = 'phpstan',
        array $paths = ['src']
    ) {
        return $this->prepareFlowWithRules($jobName, $onlyFiles, null, $mode, $context, $type, $paths);
    }

    private function prepareFlowWithExcludeFiles(
        string $jobName,
        array $excludeFiles,
        string $mode,
        ExecutionContext $context,
        string $type = 'phpstan',
        array $paths = ['src']
    ) {
        return $this->prepareFlowWithRules($jobName, null, $excludeFiles, $mode, $context, $type, $paths);
    }

    private function prepareFlowWithBothRules(
        string $jobName,
        array $onlyFiles,
        array $excludeFiles,
        string $mode,
        ExecutionContext $context,
        string $type = 'phpstan',
        array $paths = ['src']
    ) {
        return $this->prepareFlowWithRules($jobName, $onlyFiles, $excludeFiles, $mode, $context, $type, $paths);
    }

    private function prepareFlowWithRules(
        string $jobName,
        ?array $onlyFiles,
        ?array $excludeFiles,
        string $mode,
        ExecutionContext $context,
        string $type,
        array $paths
    ) {
        $jobConfig = new JobConfiguration($jobName, $type, ['paths' => $paths]);
        $jobs = [$jobName => $jobConfig];
        $jobRef = new JobRef($jobName, $onlyFiles, $excludeFiles);

        $flow = new FlowConfiguration(
            'qa',
            [$jobName],
            null,
            null,
            null,
            [$jobRef]
        );

        $config = $this->makeConfig($jobs, $flow);

        return $this->preparer->prepare($flow, $config, $context, [], [], $mode);
    }

    private function makeConfig(array $jobs, FlowConfiguration $flow): ConfigurationResult
    {
        return new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            [$flow->getName() => $flow],
            null,
            new ValidationResult()
        );
    }
}
