<?php

declare(strict_types=1);

namespace Tests\Integration\Execution;

use PHPUnit\Framework\TestCase;
use Tests\Doubles\FileUtilsFake;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\FlowDependencyGraph;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\JobRef;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * BUG-48 · a `needs` that `--only-jobs` / `--exclude-jobs` leaves out of the run.
 *
 * The parallel path waited for it for ever (100 % CPU, no output) while the
 * sequential one ran the job as if it had been met. Which path a run takes
 * depends on `processes` and on the memory sampler (`stats`, `memory-budget`),
 * so the same flow with the same filters hung or ran depending on `--stats`.
 *
 * Factors: command (`flow` · `flows`, which joins the flows in a new one with a
 * graph of its own) × path (sequential · parallel by processes · parallel by
 * stats · parallel by memory-budget) × filter (none · --only-jobs without the
 * dependency · --exclude-jobs with it) × graph (direct · transitive · several
 * needs, one in and one out · two jobs needing the one left out) × result of
 * the dependency when it runs (OK · KO · skipped by only-files).
 *
 * Invariants on every row: the run ends; every path gives the same verdict per
 * job; there is one warning per need left out by a filter, and none otherwise.
 * A hang fails the row (SIGALRM) instead of hanging the suite.
 *
 * @requires extension pcntl
 * @requires OS Linux|Darwin
 */
class FlowNeedsLeftOutTest extends TestCase
{
    private const PATHS = [
        'sequential'               => ['processes' => 1],
        'parallel by processes'    => ['processes' => 4],
        'parallel by stats'        => ['processes' => 1, 'stats' => true],
        'parallel by memory-budget' => ['processes' => 1, 'memory-budget' => ['warn-above' => 4000]],
    ];

    private const OK = 'OK';
    private const KO = 'KO';

    public function decisionTable(): array
    {
        $direct = ['a' => [], 'b' => ['a']];
        $transitive = ['a' => [], 'b' => ['a'], 'c' => ['b']];
        $several = ['a' => [], 'x' => [], 'b' => ['a', 'x']];
        $shared = ['a' => [], 'b' => ['a'], 'c' => ['a']];
        $diamond = ['a' => [], 'b' => ['a'], 'c' => ['a'], 'd' => ['b', 'c']];
        $onlyB = "Job 'b' runs without 'a': excluded by --only-jobs.";

        // [graph, scripts (exit 1 = KO), only-files skip, only-jobs, exclude-jobs, expected verdicts, expected warnings]
        return [
            '#1 direct, no filter, a OK'        => [$direct, [], [], [], [], ['a' => self::OK, 'b' => self::OK], []],
            '#2 direct, no filter, a KO'        => [$direct, ['a'], [], [], [], ['a' => self::KO, 'b' => 'needs a failed'], []],
            '#3 direct, no filter, a skipped'   => [
                $direct, [], ['a'], [], [],
                ['a' => 'no files in the change set match its only-files rule', 'b' => 'needs a was skipped'], [],
            ],
            '#4 direct, --only-jobs=b (the reported case)' => [$direct, ['a'], [], ['b'], [], ['b' => self::OK], [$onlyB]],
            '#5 direct, --exclude-jobs=a'       => [
                $direct, ['a'], [], [], ['a'],
                ['b' => self::OK], ["Job 'b' runs without 'a': excluded by --exclude-jobs."],
            ],
            '#6 transitive, --only-jobs=c'      => [
                $transitive, [], [], ['c'], [],
                ['c' => self::OK], ["Job 'c' runs without 'b': excluded by --only-jobs."],
            ],
            '#7 transitive, --exclude-jobs=b, a OK' => [
                $transitive, [], [], [], ['b'],
                ['a' => self::OK, 'c' => self::OK], ["Job 'c' runs without 'b': excluded by --exclude-jobs."],
            ],
            '#8 transitive, --exclude-jobs=b, a KO' => [
                $transitive, ['a'], [], [], ['b'],
                ['a' => self::KO, 'c' => self::OK], ["Job 'c' runs without 'b': excluded by --exclude-jobs."],
            ],
            '#9 transitive, --only-jobs=b,c'    => [$transitive, [], [], ['b', 'c'], [], ['b' => self::OK, 'c' => self::OK], [$onlyB]],
            '#10 transitive, --only-jobs=b,c, b KO' => [
                $transitive, ['b'], [], ['b', 'c'], [],
                ['b' => self::KO, 'c' => 'needs b failed'], [$onlyB],
            ],
            '#11 several, --exclude-jobs=x, a OK' => [
                $several, [], [], [], ['x'],
                ['a' => self::OK, 'b' => self::OK], ["Job 'b' runs without 'x': excluded by --exclude-jobs."],
            ],
            '#12 several, --exclude-jobs=x, a KO' => [
                $several, ['a'], [], [], ['x'],
                ['a' => self::KO, 'b' => 'needs a failed'], ["Job 'b' runs without 'x': excluded by --exclude-jobs."],
            ],
            '#13 several, --exclude-jobs=x, a skipped' => [
                $several, [], ['a'], [], ['x'],
                ['a' => 'no files in the change set match its only-files rule', 'b' => 'needs a was skipped'],
                ["Job 'b' runs without 'x': excluded by --exclude-jobs."],
            ],
            '#14 several, --only-jobs=a,b'      => [
                $several, [], [], ['a', 'b'], [],
                ['a' => self::OK, 'b' => self::OK], ["Job 'b' runs without 'x': excluded by --only-jobs."],
            ],
            '#15 shared, --only-jobs=b,c'       => [
                $shared, [], [], ['b', 'c'], [],
                ['b' => self::OK, 'c' => self::OK],
                [$onlyB, "Job 'c' runs without 'a': excluded by --only-jobs."],
            ],
            '#16 shared, --only-jobs=a'         => [$shared, [], [], ['a'], [], ['a' => self::OK], []],
            '#17 transitive, no filter, a KO'   => [
                $transitive, ['a'], [], [], [],
                ['a' => self::KO, 'b' => 'needs a failed', 'c' => 'needs b was skipped'], [],
            ],
            '#18 diamond, no filter, a KO'      => [
                $diamond, ['a'], [], [], [],
                ['a' => self::KO, 'b' => 'needs a failed', 'c' => 'needs a failed', 'd' => 'needs b, c were skipped'], [],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider decisionTable
     * @param array<string, string[]> $graph job => needs, in declaration order
     * @param string[] $failing jobs whose script exits 1
     * @param string[] $skippedByOnlyFiles jobs whose only-files matches nothing
     * @param string[] $onlyJobs
     * @param string[] $excludeJobs
     * @param array<string, string> $expected job => OK, KO or its skip reason
     * @param string[] $expectedWarnings
     */
    public function every_path_ends_with_the_same_verdict(
        array $graph,
        array $failing,
        array $skippedByOnlyFiles,
        array $onlyJobs,
        array $excludeJobs,
        array $expected,
        array $expectedWarnings
    ): void {
        $preparer = new FlowPreparer(new JobRegistry());
        foreach (self::PATHS as $path => $options) {
            foreach (['flow', 'flows'] as $command) {
                $config = $this->config($graph, $failing, $skippedByOnlyFiles, $options);
                $invocation = [$this->changeSet(), $excludeJobs, $onlyJobs, ExecutionMode::FAST];
                $plan = $command === 'flow'
                    ? $preparer->prepare($config->getFlow('qa'), $config, ...$invocation)
                    : $preparer->prepareMultiple(['qa'], 'qa', $config, $config->getGlobalOptions(), ...$invocation);

                $results = $this->withAlarm("$command, $path", function () use ($plan): array {
                    return (new FlowExecutor(new NullOutputHandler()))->execute($plan)->getJobResults();
                });

                $this->assertSame($expected, $this->verdicts($results), "Verdicts, $command, $path");
                $warnings = array_values(array_filter(
                    $config->getValidation()->getWarnings(),
                    static fn (string $warning): bool => strpos($warning, 'runs without') !== false
                ));
                $this->assertSame($expectedWarnings, $warnings, "Warnings, $command, $path");
            }
        }
    }

    /**
     * @test
     * The report still says what each job declared: `b` needs `a` even when
     * the run counted `a` as met.
     */
    public function the_report_keeps_the_declared_needs(): void
    {
        $config = $this->config(['a' => [], 'b' => ['a']], [], [], self::PATHS['parallel by stats']);
        $plan = (new FlowPreparer(new JobRegistry()))->prepare($config->getFlow('qa'), $config, null, [], ['b']);

        $results = $this->withAlarm('parallel by stats', function () use ($plan): array {
            return (new FlowExecutor(new NullOutputHandler()))->execute($plan)->getJobResults();
        });

        $this->assertSame(['a'], $results[0]->getNeeds());
    }

    /**
     * @param array<string, string[]> $graph
     * @param string[] $failing
     * @param string[] $skippedByOnlyFiles
     * @param array<string, mixed> $options
     */
    private function config(array $graph, array $failing, array $skippedByOnlyFiles, array $options): ConfigurationResult
    {
        $validation = new ValidationResult();
        $refs = [];
        $jobs = [];
        foreach ($graph as $name => $needs) {
            $onlyFiles = in_array($name, $skippedByOnlyFiles, true) ? ['nothing/**'] : null;
            $refs[] = new JobRef($name, $onlyFiles, null, $needs);
            $script = in_array($name, $failing, true) ? 'exit 1' : 'true';
            $jobs[$name] = new JobConfiguration($name, 'custom', ['type' => 'custom', 'script' => $script]);
        }
        $dependencyGraph = FlowDependencyGraph::build('qa', $refs, $validation);
        $this->assertNotNull($dependencyGraph, implode('; ', $validation->getErrors()));
        $flow = new FlowConfiguration('qa', array_keys($graph), null, null, null, $refs, null, $dependencyGraph);

        return new ConfigurationResult(
            'alfil.php',
            OptionsConfiguration::fromArray($options, $validation),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );
    }

    /** Something staged, so the fast mode runs the (non-accelerable) jobs and only-files can skip. */
    private function changeSet(): ExecutionContext
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['README.md']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['README.md']);

        return ExecutionContext::forFastMode($fileUtils);
    }

    /**
     * @param JobResult[] $results
     * @return array<string, string>
     */
    private function verdicts(array $results): array
    {
        $verdicts = [];
        foreach ($results as $result) {
            $verdicts[$result->getJobName()] = $result->isSkipped()
                ? (string) $result->getSkipReason()
                : ($result->isSuccess() ? self::OK : self::KO);
        }
        ksort($verdicts);

        return $verdicts;
    }

    /**
     * Run $run, failing instead of hanging when it does not return in 10s.
     *
     * @param callable(): JobResult[] $run
     * @return JobResult[]
     */
    private function withAlarm(string $path, callable $run): array
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($path): void {
            throw new \RuntimeException("The run did not end ($path): the queue is stuck.");
        });
        pcntl_alarm(10);
        try {
            return $run();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }
}
