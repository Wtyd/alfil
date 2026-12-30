<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\FileUtilsFake;
use Tests\Unit\Output\RoutingBufferedOutput;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Configuration\Exception\ConfigurationFileNotFoundException;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\FlowRunner;
use Wtyd\Alfil\Execution\FlowRunRequest;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Output\ConditionsHeaderEmitter;
use Wtyd\Alfil\Output\ConfigWarningsEmitter;
use Wtyd\Alfil\Output\FlowResultRenderer;
use Wtyd\Alfil\Output\Heartbeat;
use Wtyd\Alfil\Output\NullOutputHandler;
use Wtyd\Alfil\Output\RenderOptions;

/**
 * Unit tests for FlowRunner::prepare() and FlowRunner::run() — the
 * pure-orchestration entry point that replaced the FlowCommand::handle()
 * body in Phase 2c.
 */
class FlowRunnerTest extends UnitTestCase
{
    private FileUtilsFake $fileUtils;

    private FlowPreparer $preparer;

    protected function setUp(): void
    {
        $this->fileUtils = new FileUtilsFake();
        $this->preparer = new FlowPreparer(new JobRegistry());
    }

    /** @test */
    public function parser_exception_is_returned_as_failure(): void
    {
        $parser = $this->fakeParser(function () {
            throw new ConfigurationFileNotFoundException('boom from parser');
        });

        $prep = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['flowName' => 'qa']));

        $this->assertFalse($prep->success);
        $this->assertSame(['boom from parser'], $prep->errors);
    }

    /** @test */
    public function validation_errors_are_returned_as_failure(): void
    {
        $validation = new ValidationResult();
        $validation->addError('jobs.foo.paths is required');
        $config = $this->configWith(['qa'], [], $validation);
        $parser = $this->fakeParser(fn() => $config);

        $prep = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['flowName' => 'qa']));

        $this->assertFalse($prep->success);
        $this->assertSame(['jobs.foo.paths is required'], $prep->errors);
    }

    /** @test */
    public function unknown_flow_returns_failure_with_available_list(): void
    {
        $config = $this->configWith(['qa', 'lint'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);

        $prep = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['flowName' => 'nonexistent']));

        $this->assertFalse($prep->success);
        $this->assertCount(2, $prep->errors);
        $this->assertStringContainsString("'nonexistent' is not defined", $prep->errors[0]);
        $this->assertStringContainsString('qa, lint', $prep->errors[1]);
    }

    /** @test */
    public function exclude_and_only_jobs_together_fails(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);

        $prep = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))
            ->prepare($this->req([
                'flowName' => 'qa',
                'excludeJobs' => ['phpcs_src'],
                'onlyJobs' => ['phpstan_src'],
            ]));

        $this->assertFalse($prep->success);
        $this->assertStringContainsString('cannot be used together', $prep->errors[0]);
    }

    /** @test */
    public function happy_path_returns_plan_and_resolution(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);

        $prep = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['flowName' => 'qa']));

        $this->assertTrue($prep->success);
        $this->assertNotNull($prep->plan);
        $this->assertNotNull($prep->resolution);
        $this->assertSame($config, $prep->config);
    }

    /**
     * @test
     * @dataProvider flowsOnADetachedHead
     *
     * @param array<string, mixed> $declaration
     */
    public function a_detached_head_stops_only_a_flow_that_has_to_match_on(
        array $declaration,
        ?string $cliBranch,
        bool $stops
    ): void {
        putenv('GITHUB_REF_NAME'); // on a CI runner it answers before git does
        $validation = new ValidationResult();
        $config = new ConfigurationResult(
            '/tmp/alfil.php',
            new OptionsConfiguration(false, 1),
            ['lint' => new JobConfiguration('lint', 'custom', ['script' => 'true'])],
            ['qa' => FlowConfiguration::fromArray('qa', ['jobs' => ['lint']] + $declaration, ['lint'], $validation)],
            null,
            $validation
        );
        $this->fileUtils->setCurrentBranch('HEAD');

        $prep = $this->makeRunner($this->fakeParser(fn() => $config), $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['cliBranch' => $cliBranch]));

        $message = 'Could not determine current branch: detached HEAD.'
            . ' Use --branch=<name> or set the ALFIL_BRANCH environment variable.';
        $this->assertSame([!$stops, $stops ? [$message] : []], [$prep->success, $prep->errors]);
    }

    public function flowsOnADetachedHead(): array
    {
        $on = ['on' => ['*' => ['execution' => 'full']]];

        return [
            'with on'               => [$on, null, true],
            'with on, and --branch' => [$on, 'topic', false],
            'without on'            => [[], null, false],
        ];
    }

    /**
     * @test
     * @dataProvider mainBranchCases
     *
     * The branch that --fast-branch diffs against is the one of the config; the
     * one detected in the repository is used only when the config names none.
     *
     * @param string[] $expectedDiffedAgainst
     */
    public function the_configured_main_branch_wins_over_the_detected_one(
        ?string $configured,
        ?string $detected,
        array $expectedDiffedAgainst
    ): void {
        $this->fileUtils->setBranchDiffFiles([]);
        $this->fileUtils->setDetectedMainBranch($detected);
        $config = new ConfigurationResult(
            '/tmp/alfil.php',
            new OptionsConfiguration(false, 1, $configured),
            ['lint' => new JobConfiguration('lint', 'phpcs', ['paths' => ['src']])],
            ['qa' => new FlowConfiguration('qa', ['lint'])],
            null,
            new ValidationResult()
        );

        $prep = $this->makeRunner($this->fakeParser(fn() => $config), $this->createMock(FlowExecutor::class))
            ->prepare($this->req(['invocationMode' => ExecutionMode::FAST_BRANCH]));

        $this->assertTrue($prep->success);
        $this->assertSame($expectedDiffedAgainst, $this->fileUtils->diffedAgainst);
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

    /** @test */
    public function run_returns_zero_when_executor_succeeds(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());

        $exit = $this->makeRunner($parser, $executor)->run(
            $this->req(['flowName' => 'qa']),
            new RoutingBufferedOutput(),
            $this->renderOpts()
        );

        $this->assertSame(0, $exit);
    }

    /** @test */
    public function run_returns_one_when_executor_fails(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->failedResult());

        $exit = $this->makeRunner($parser, $executor)->run(
            $this->req(['flowName' => 'qa']),
            new RoutingBufferedOutput(),
            $this->renderOpts()
        );

        $this->assertSame(1, $exit);
    }

    /** @test */
    public function run_propagates_dry_run_flag_to_executor(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);
        $executor = $this->createMock(FlowExecutor::class);
        $executor->expects($this->once())
            ->method('execute')
            ->with($this->anything(), true)
            ->willReturn($this->successfulResult());

        $this->makeRunner($parser, $executor)->run(
            $this->req(['flowName' => 'qa', 'dryRun' => true]),
            new RoutingBufferedOutput(),
            $this->renderOpts()
        );
    }

    /** @test */
    public function failed_preparation_emits_errors_to_output(): void
    {
        $parser = $this->fakeParser(function () {
            throw new ConfigurationFileNotFoundException('parse boom');
        });
        $output = new RoutingBufferedOutput();

        $exit = $this->makeRunner($parser, $this->createMock(FlowExecutor::class))->run(
            $this->req(['flowName' => 'qa']),
            $output,
            $this->renderOpts()
        );

        $this->assertSame(1, $exit);
        $this->assertNotEmpty($output->lines);
        $this->assertStringContainsString('parse boom', $output->lines[0]);
    }

    /** @test */
    public function monitor_flag_triggers_monitor_report(): void
    {
        $config = $this->configWith(['qa'], ['phpcs_src']);
        $parser = $this->fakeParser(fn() => $config);
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());

        $renderer = $this->createMock(FlowResultRenderer::class);
        // The render options carry the format, which decides the channel of the
        // report: a runner that did not hand them over would put it on stdout.
        $renderOptions = $this->renderOpts();
        $renderer->expects($this->once())
            ->method('renderMonitorReport')
            ->with($this->anything(), $this->identicalTo($renderOptions), $this->anything());

        $runner = new FlowRunner(
            $parser,
            $this->preparer,
            $this->fileUtils,
            $executor,
            $renderer,
            $this->createMock(ConditionsHeaderEmitter::class),
            $this->createMock(ConfigWarningsEmitter::class)
        );

        $runner->run(
            $this->req(['flowName' => 'qa', 'monitor' => true]),
            new RoutingBufferedOutput(),
            $renderOptions
        );
    }

    // ── FEAT-25 · runRepeated() ──────────────────────────────────────────

    /** @test */
    public function run_repeated_executes_the_plan_once_per_pass_and_emits_the_header_once(): void
    {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->expects($this->exactly(3))->method('execute')->willReturn($this->successfulResult());
        $header = $this->createMock(ConditionsHeaderEmitter::class);
        $header->expects($this->once())->method('emit');

        $runner = $this->makeRepeatRunner($executor, $header, $this->createMock(FlowResultRenderer::class));
        $runner->runRepeated($this->req(['repeat' => 3]), new RoutingBufferedOutput(), $this->renderOpts());
    }

    /** @test */
    public function run_repeated_runs_the_executor_silently_and_without_structured_tool_output(): void
    {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());
        $executor->expects($this->once())->method('setOutputHandler')->with($this->isInstanceOf(NullOutputHandler::class));
        $executor->expects($this->once())->method('setStructuredFormat')->with(false);

        $runner = $this->makeRepeatRunner($executor, $this->createMock(ConditionsHeaderEmitter::class), $this->createMock(FlowResultRenderer::class));
        $runner->runRepeated($this->req(['repeat' => 2]), new RoutingBufferedOutput(), $this->renderOpts());
    }

    /** @test */
    public function run_repeated_in_json_writes_only_the_flap_report(): void
    {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());
        $renderer = $this->createMock(FlowResultRenderer::class);
        $renderer->expects($this->once())->method('writeStructuredPayload')->with(
            $this->callback(function (string $json): bool {
                $decoded = json_decode($json, true);
                return is_array($decoded) && $decoded['version'] === 1 && $decoded['repeat'] === 2;
            })
        );
        $output = new RoutingBufferedOutput();

        $exit = $this->makeRepeatRunner($executor, $this->createMock(ConditionsHeaderEmitter::class), $renderer)
            ->runRepeated($this->req(['repeat' => 2]), $output, new RenderOptions('json', null, false, false, false, []));

        $this->assertSame([[], 1], [$output->lines, $exit], 'nothing else on stdout; no junit file was written, so it is inconclusive');
    }

    /**
     * Under `--format=json` the per-pass line is an advisory for a person: it
     * is written when someone is watching (stderr is a terminal) or when it
     * was asked for (`--show-progress`). The buffer has no error side, so the
     * line lands in it and can be counted.
     *
     * | --show-progress | stderr is a terminal | pass lines |
     * |-----------------|----------------------|------------|
     * | no              | no                   | none       |
     * | no              | yes                  | one a pass |
     * | yes             | no                   | one a pass |
     * | yes             | yes                  | one a pass |
     *
     * @test
     * @dataProvider passProgressCases
     */
    public function run_repeated_in_json_reports_each_pass_only_to_someone_watching(
        bool $showProgress,
        bool $stderrIsTty,
        bool $reported
    ): void {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());
        $output = new RoutingBufferedOutput();

        $this->makeRepeatRunner(
            $executor,
            $this->createMock(ConditionsHeaderEmitter::class),
            $this->createMock(FlowResultRenderer::class),
            $stderrIsTty
        )->runRepeated($this->req(['repeat' => 2]), $output, new RenderOptions('json', null, false, false, $showProgress, []));

        $this->assertSame($reported ? ['Pass 1/2: ', 'Pass 2/2: '] : [], array_map(
            static fn(string $line): string => substr($line, 0, 10),
            $output->lines
        ));
    }

    /** @return array<string, array{0: bool, 1: bool, 2: bool}> */
    public function passProgressCases(): array
    {
        return [
            'nobody watching, not asked for' => [false, false, false],
            'a terminal on stderr'           => [false, true, true],
            '--show-progress'                => [true, false, true],
            'both'                           => [true, true, true],
        ];
    }

    /**
     * `--no-ansi` and `NO_COLOR` reach the line that `--show-progress` writes
     * every minute while the passes run.
     *
     * @test
     * @dataProvider heartbeatColorCases
     */
    public function run_repeated_with_show_progress_beats_in_color_unless_it_is_off(bool $noColor): void
    {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturn($this->successfulResult());
        $executor->expects($this->once())->method('setHeartbeat')
            ->with($this->equalTo(new Heartbeat(null, Heartbeat::INTERVAL_SECONDS, null, !$noColor)));
        $renderOptions = new RenderOptions('', null, false, false, true, []);
        $renderOptions->noColor = $noColor;

        $this->makeRepeatRunner($executor, $this->createMock(ConditionsHeaderEmitter::class), $this->createMock(FlowResultRenderer::class))
            ->runRepeated($this->req(['repeat' => 2]), new RoutingBufferedOutput(), $renderOptions);
    }

    /** @return array<string, array{0: bool}> */
    public function heartbeatColorCases(): array
    {
        return [
            'color on'  => [false],
            'color off' => [true],
        ];
    }

    /**
     * `--keep-junit` with a directory that cannot be used is found out before
     * the first pass (tests/Unit/Flaky/factors.md, table D, I3).
     *
     * @test
     */
    public function run_repeated_runs_no_pass_when_the_keep_junit_directory_cannot_be_used(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'keep-junit-');
        $executor = $this->createMock(FlowExecutor::class);
        $executor->expects($this->never())->method('execute');
        $output = new RoutingBufferedOutput();

        try {
            $exit = $this->makeRepeatRunner($executor, $this->createMock(ConditionsHeaderEmitter::class), $this->createMock(FlowResultRenderer::class))
                ->runRepeated($this->req(['repeat' => 2, 'keepJunitDir' => $file]), $output, $this->renderOpts());
        } finally {
            unlink($file);
        }

        $this->assertSame([1, ["<error>--keep-junit: '$file' is not a directory.</error>"]], [$exit, $output->lines]);
    }

    /**
     * The directory is made ready before the first pass, and a pass that
     * wrote no junit file leaves nothing in it.
     *
     * @test
     */
    public function run_repeated_prepares_the_keep_junit_directory_and_copies_nothing_for_a_missing_file(): void
    {
        $dir = sys_get_temp_dir() . '/keep-junit-' . uniqid();
        $executor = $this->createMock(FlowExecutor::class);
        $executor->expects($this->exactly(2))->method('execute')->willReturn($this->successfulResult());

        try {
            $this->makeRepeatRunner($executor, $this->createMock(ConditionsHeaderEmitter::class), $this->createMock(FlowResultRenderer::class))
                ->runRepeated($this->req(['repeat' => 2, 'keepJunitDir' => $dir]), new RoutingBufferedOutput(), $this->renderOpts());

            $this->assertSame(['.', '..'], scandir($dir));
        } finally {
            @rmdir($dir);
        }
    }

    /**
     * A flow whose only job declares a junit file that is never written.
     *
     * Whether stderr is a terminal is pinned: left to the real stream, the
     * runner writes its per-pass progress when the suite is launched from an
     * interactive shell and keeps quiet under CI, and a test would pass or
     * fail depending on who runs it.
     */
    private function makeRepeatRunner(
        FlowExecutor $executor,
        ConditionsHeaderEmitter $header,
        FlowResultRenderer $renderer,
        bool $stderrIsTty = false
    ): FlowRunner {
        $config = new ConfigurationResult(
            '/tmp/githooks.php',
            new OptionsConfiguration(false, 1),
            ['suite' => new JobConfiguration('suite', 'custom', ['script' => 'true', 'junit' => sys_get_temp_dir() . '/flow-runner-repeat-' . uniqid() . '.xml'])],
            ['qa' => new FlowConfiguration('qa', ['suite'])],
            null,
            new ValidationResult()
        );

        $runner = new class (
            $this->fakeParser(fn() => $config),
            $this->preparer,
            $this->fileUtils,
            $executor,
            $renderer,
            $header,
            $this->createMock(ConfigWarningsEmitter::class)
        ) extends FlowRunner {
            public bool $stderrIsTty = false;

            protected function stderrIsTty(): bool
            {
                return $this->stderrIsTty;
            }
        };
        $runner->stderrIsTty = $stderrIsTty;

        return $runner;
    }

    private function makeRunner(ConfigurationParser $parser, FlowExecutor $executor): FlowRunner
    {
        return new FlowRunner(
            $parser,
            $this->preparer,
            $this->fileUtils,
            $executor,
            $this->createMock(FlowResultRenderer::class),
            $this->createMock(ConditionsHeaderEmitter::class),
            $this->createMock(ConfigWarningsEmitter::class)
        );
    }

    private function successfulResult(): FlowResult
    {
        $result = $this->createMock(FlowResult::class);
        $result->method('isSuccess')->willReturn(true);
        $result->method('getJobResults')->willReturn([]);
        return $result;
    }

    private function failedResult(): FlowResult
    {
        $result = $this->createMock(FlowResult::class);
        $result->method('isSuccess')->willReturn(false);
        $result->method('getJobResults')->willReturn([]);
        return $result;
    }

    /**
     * @param string[] $flowNames
     * @param string[] $jobNames
     */
    private function configWith(array $flowNames, array $jobNames, ?ValidationResult $validation = null): ConfigurationResult
    {
        $flows = [];
        foreach ($flowNames as $flowName) {
            $flows[$flowName] = new FlowConfiguration($flowName, $jobNames);
        }
        $jobs = [];
        foreach ($jobNames as $jobName) {
            $jobs[$jobName] = new JobConfiguration($jobName, 'custom', ['script' => 'true']);
        }
        return new ConfigurationResult(
            '/tmp/githooks.php',
            new OptionsConfiguration(false, 1),
            $jobs,
            $flows,
            null,
            $validation ?? new ValidationResult()
        );
    }

    private function fakeParser(callable $resolver): ConfigurationParser
    {
        return new class ($resolver) extends ConfigurationParser {
            /** @var callable */
            private $resolver;

            public function __construct(callable $resolver)
            {
                $this->resolver = $resolver;
            }

            public function parse(string $configFile = ''): ConfigurationResult
            {
                $result = ($this->resolver)();
                if ($result instanceof ConfigurationResult) {
                    return $result;
                }
                throw $result;
            }
        };
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function req(array $overrides = []): FlowRunRequest
    {
        $defaults = [
            'flowName' => 'qa',
            'configFile' => '/tmp/githooks.php',
            'cliFailFast' => null,
            'cliProcesses' => null,
            'excludeJobs' => [],
            'onlyJobs' => [],
            'inputFiles' => null,
            'invocationMode' => null,
            'timeBudgetWarn' => null,
            'timeBudgetFail' => null,
            'timeBudgetDisabled' => false,
            'memoryWarnAbove' => null,
            'memoryFailAbove' => null,
            'memoryBudgetDisabled' => false,
            'cliAllocator' => null,
            'cliStats' => null,
            'cliBranch' => null,
            'dryRun' => false,
            'monitor' => false,
            'repeat' => 1,
            'keepJunitDir' => null,
        ];
        $m = array_merge($defaults, $overrides);
        return new FlowRunRequest(
            $m['flowName'],
            $m['configFile'],
            $m['cliFailFast'],
            $m['cliProcesses'],
            $m['excludeJobs'],
            $m['onlyJobs'],
            $m['inputFiles'],
            $m['invocationMode'],
            $m['timeBudgetWarn'],
            $m['timeBudgetFail'],
            $m['timeBudgetDisabled'],
            $m['memoryWarnAbove'],
            $m['memoryFailAbove'],
            $m['memoryBudgetDisabled'],
            $m['cliAllocator'],
            $m['cliStats'],
            $m['cliBranch'],
            $m['dryRun'],
            $m['monitor'],
            false,
            $m['repeat'],
            1,
            $m['keepJunitDir']
        );
    }

    private function renderOpts(): RenderOptions
    {
        return new RenderOptions('', null, false, false, false, []);
    }
}
