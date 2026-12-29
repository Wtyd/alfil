<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Doubles\FileUtilsFake;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * BUG-53 — when fast-branch cannot find where the branch left the main one,
 * the run falls back to `fast-branch-fallback` and says why, once per run.
 *
 * Factors: reason (the finder's, or none) × fallback (full, fast) × accelerable
 * jobs in the run (0, 1, several) × base found or not.
 * Invariant: exactly one warning when the base is not found, none when it is.
 */
class FlowPreparerBranchFallbackWarningTest extends UnitTestCase
{
    private function config(array $jobNames, array $options, array $job = ['type' => 'phpstan', 'paths' => ['src']]): ConfigurationResult
    {
        $jobs = [];
        foreach ($jobNames as $name) {
            $jobs[$name] = new JobConfiguration($name, $job['type'], $job);
        }

        return new ConfigurationResult(
            'alfil.php',
            OptionsConfiguration::fromArray($options, new ValidationResult()),
            $jobs,
            ['qa' => new FlowConfiguration('qa', $jobNames)],
            null,
            new ValidationResult()
        );
    }

    private function context(?array $branchDiff, ?string $reason): ExecutionContext
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles($branchDiff);
        $fileUtils->setBranchDiffFailure($reason);
        $fileUtils->setModifiedfiles(['src/A.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/A.php']);

        return ExecutionContext::create($fileUtils, 'master');
    }

    /** @return string[] */
    private function fallbackWarnings(ConfigurationResult $config): array
    {
        return array_values(array_filter(
            $config->getValidation()->getWarnings(),
            static fn (string $warning): bool => strpos($warning, 'fast-branch:') === 0
        ));
    }

    public function fallbackProvider(): array
    {
        $fetch = 'no common ancestor with origin/master (could not fetch master from origin)';
        $time = 'no common ancestor with origin/master (fetching from origin took more than 60s)';
        $depth = 'no common ancestor with origin/master (not in the last 1250 commits of each branch)';
        $history = 'no common ancestor with origin/master (the branches share no history)';
        $plain = 'no common ancestor with origin/master';

        $rows = [];
        foreach (['fetch failed' => $fetch, 'timed out' => $time, 'too deep' => $depth, 'no history' => $history] as $label => $reason) {
            foreach (['full', 'fast'] as $fallback) {
                foreach ([1, 3] as $jobs) {
                    $rows["$label, fallback $fallback, $jobs job(s)"] = [$reason, $fallback, $jobs, "fast-branch: $reason. Running $fallback."];
                }
            }
        }
        $rows['no reason from the finder'] = [null, 'full', 2, "fast-branch: $plain. Running full."];

        return $rows;
    }

    /**
     * @test
     * @dataProvider fallbackProvider
     */
    public function a_run_that_cannot_find_the_base_says_why_once(?string $reason, string $fallback, int $jobCount, string $expected): void
    {
        $names = array_map(static fn (int $i): string => "phpstan_$i", range(1, $jobCount));
        $config = $this->config($names, ['fast-branch-fallback' => $fallback]);

        (new FlowPreparer(new JobRegistry()))->prepare(
            $config->getFlows()['qa'],
            $config,
            $this->context(null, $reason),
            [],
            [],
            ExecutionMode::FAST_BRANCH
        );

        $this->assertSame([$expected], $this->fallbackWarnings($config));
    }

    /**
     * With the diff, these jobs would not run when the branch changes nothing:
     * without it they always do.
     *
     * @test
     * @dataProvider jobsThatTheModeDoesNotFilter
     */
    public function a_run_without_accelerable_jobs_says_why_once_too(array $job, string $fallback): void
    {
        $config = $this->config(['first', 'second'], ['fast-branch-fallback' => $fallback], $job);

        $plan = (new FlowPreparer(new JobRegistry()))->prepare(
            $config->getFlows()['qa'],
            $config,
            $this->context(null, null),
            [],
            [],
            ExecutionMode::FAST_BRANCH
        );

        $this->assertCount(2, $plan->getJobs());
        $this->assertSame(
            ["fast-branch: no common ancestor with origin/master. Running $fallback."],
            $this->fallbackWarnings($config)
        );
    }

    public function jobsThatTheModeDoesNotFilter(): array
    {
        return [
            'not accelerable, fallback full' => [['type' => 'phpunit'], 'full'],
            'not accelerable, fallback fast' => [['type' => 'phpunit'], 'fast'],
            'without paths'                  => [['type' => 'phpstan'], 'full'],
        ];
    }

    /** @test */
    public function a_run_that_finds_the_base_says_nothing(): void
    {
        $config = $this->config(['phpstan_1', 'phpstan_2'], ['fast-branch-fallback' => 'full']);

        (new FlowPreparer(new JobRegistry()))->prepare(
            $config->getFlows()['qa'],
            $config,
            $this->context(['src/A.php'], 'ignored'),
            [],
            [],
            ExecutionMode::FAST_BRANCH
        );

        $this->assertSame([], $this->fallbackWarnings($config));
    }

    /** @test */
    public function a_run_in_another_mode_says_nothing(): void
    {
        $config = $this->config(['phpstan_1'], ['fast-branch-fallback' => 'full']);

        (new FlowPreparer(new JobRegistry()))->prepare(
            $config->getFlows()['qa'],
            $config,
            $this->context(null, 'could not fetch'),
            [],
            [],
            ExecutionMode::FAST
        );

        $this->assertSame([], $this->fallbackWarnings($config));
    }

    /** @test `alfil job` is a run too: it gets the same warning. */
    public function a_single_job_run_says_why_as_well(): void
    {
        $config = $this->config(['phpstan_1'], []);

        (new FlowPreparer(new JobRegistry()))->prepareSingleJob(
            $config->getJobs()['phpstan_1'],
            $config->getGlobalOptions(),
            $this->context(null, null),
            ExecutionMode::FAST_BRANCH,
            '',
            $config
        );

        $this->assertSame(['fast-branch: no common ancestor with origin/master. Running full.'], $this->fallbackWarnings($config));
    }
}
