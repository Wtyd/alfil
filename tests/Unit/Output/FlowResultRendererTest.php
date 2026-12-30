<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Execution\MemoryBudgetState;
use Wtyd\Alfil\Execution\TimeBudgetState;
use Wtyd\Alfil\Output\CI\GitHubActionsDecorator;
use Wtyd\Alfil\Output\CI\GitLabCIDecorator;
use Wtyd\Alfil\Output\ClaudeCodeResultFormatter;
use Wtyd\Alfil\Output\DashboardOutputHandler;
use Wtyd\Alfil\Output\FlowResultRenderer;
use Wtyd\Alfil\Output\ProgressOutputHandler;
use Wtyd\Alfil\Output\RenderOptions;
use Wtyd\Alfil\Output\StreamingTextOutputHandler;
use Tests\Utils\TestCase\UnitTestCase;

/**
 * Restored unit coverage for the renderer's orchestration (handler selection,
 * tool-JSON flag, CI decorator wrapping, format dispatch), ported from the
 * deleted `FormatsOutputTraitTest` onto the extracted {@see FlowResultRenderer}.
 * The live-dashboard append/redraw decision is covered separately by
 * {@see FlowResultRendererTtyModeTest}; the formatter serialization by the
 * per-formatter tests (Json/Junit/Sarif/CodeClimate/ClaudeCode).
 *
 * Tabla de factores — applyFormat() (selección de handler):
 *
 * | format family                         | processes | jobs | → handler        | wrap CI |
 * |---------------------------------------|-----------|------|------------------|---------|
 * | clean-stdout (json/junit/sarif/cc/cc-code) | *    | *    | Progress         | nunca   |
 * | text                                  | ≤1        | *    | StreamingText    | sí      |
 * | text                                  | >1        | ≤1   | StreamingText    | sí      |
 * | text                                  | >1        | >1   | Dashboard        | sí      |
 *
 * Flag tool-JSON (needsToolJsonOutput → setStructuredFormat): codeclimate/sarif → true, lo pida `--format`,
 * `--report-*` o `reports` (este, salvo con `--no-reports`); resto → false.
 * Wrap CI: CIEnvironment GITHUB→GitHubActionsDecorator, GITLAB→GitLabCIDecorator, NONE/noCI→sin wrap.
 */
class FlowResultRendererTest extends UnitTestCase
{
    /** @var string|false */
    private $savedGithub;
    /** @var string|false */
    private $savedGitlab;

    protected function setUp(): void
    {
        // Deterministic CI detection: this suite may itself run under CI, so
        // clear both markers and let each test opt into a specific environment.
        $this->savedGithub = getenv('GITHUB_ACTIONS');
        $this->savedGitlab = getenv('GITLAB_CI');
        putenv('GITHUB_ACTIONS');
        putenv('GITLAB_CI');
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('GITHUB_ACTIONS', $this->savedGithub);
        $this->restoreEnv('GITLAB_CI', $this->savedGitlab);
    }

    /** @param string|false $value */
    private function restoreEnv(string $name, $value): void
    {
        if ($value === false) {
            putenv($name);
            return;
        }
        putenv("$name=$value");
    }

    /**
     * Run applyFormat against a mocked executor/plan and return the handler the
     * renderer installed, plus whether structured (tool-JSON) mode was forced.
     *
     * @param array<string,string> $configReports
     * @param array<string,string> $cliReports
     * @return array{handler: mixed, structured: bool|null}
     */
    private function applyFormat(
        string $format,
        int $processes,
        int $jobCount,
        bool $noCI = true,
        array $configReports = [],
        bool $noReports = false,
        array $cliReports = []
    ): array {
        $captured = null;
        $structured = null;

        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('setOutputHandler')->willReturnCallback(function ($h) use (&$captured) {
            $captured = $h;
        });
        $executor->method('setStructuredFormat')->willReturnCallback(function ($b) use (&$structured) {
            $structured = $b;
        });

        $plan = $this->createMock(FlowPlan::class);
        $plan->method('getOptions')->willReturn(new OptionsConfiguration(false, $processes, null, 'full', '', $configReports));
        $plan->method('getJobs')->willReturn(array_fill(0, $jobCount, 'job'));

        $output = new BufferedOutput();
        $options = new RenderOptions($format, null, $noReports, $noCI, false, $cliReports);

        (new FlowResultRenderer(new Container()))->applyFormat($executor, $plan, $options, $output);

        return ['handler' => $captured, 'structured' => $structured];
    }

    /**
     * Same call as {@see applyFormat()} but against a caller-supplied stream, so
     * a test can observe which stream the renderer writes advisories to.
     */
    private function applyFormatTo(string $format, OutputInterface $output): void
    {
        $planOptions = $this->createMock(OptionsConfiguration::class);
        $planOptions->method('getProcesses')->willReturn(1);
        $planOptions->method('getReports')->willReturn([]);

        $plan = $this->createMock(FlowPlan::class);
        $plan->method('getOptions')->willReturn($planOptions);
        $plan->method('getJobs')->willReturn(['job']);

        (new FlowResultRenderer(new Container()))->applyFormat(
            $this->createMock(FlowExecutor::class),
            $plan,
            new RenderOptions($format, null, true, true, false, []),
            $output
        );
    }

    /**
     * An unknown `--format` is an advisory, not payload: it must reach stderr so
     * stdout stays exactly what the caller asked for. The diagnostic commands
     * (`conf:check`, `status`, `system:info`) already behave this way; the
     * execution commands were writing it to stdout.
     *
     * @test
     */
    public function unknown_format_warning_goes_to_stderr_when_a_console_is_available()
    {
        $stderr = new BufferedOutput();
        $stdout = $this->consoleOutputWithErrorStream($stderr);

        $this->applyFormatTo('csv', $stdout);

        // The whole sentence: what makes the advisory useful is the list of
        // formats that WOULD have worked, and a substring match on the first
        // half cannot tell a well-formed message from a scrambled one.
        $this->assertStringContainsString(
            "Unknown format 'csv'. Using text output. "
            . 'Valid formats: text, json, junit, sarif, codeclimate, agent-hook, claude-code.',
            $stderr->fetch()
        );
        $this->assertStringNotContainsString('Unknown format', $stdout->fetch());
    }

    /**
     * A buffered stand-in for ConsoleOutput: captures stdout like any
     * BufferedOutput while exposing the separate error stream the renderer is
     * supposed to route advisories to.
     */
    private function consoleOutputWithErrorStream(OutputInterface $stderr): BufferedOutput
    {
        return new class ($stderr) extends BufferedOutput implements ConsoleOutputInterface {
            private OutputInterface $errorOutput;

            public function __construct(OutputInterface $errorOutput)
            {
                parent::__construct();
                $this->errorOutput = $errorOutput;
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->errorOutput;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->errorOutput = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('Not needed by this test.');
            }
        };
    }

    /**
     * The production shape: commands hand the renderer their Illuminate
     * OutputStyle, which *wraps* a ConsoleOutput without implementing
     * ConsoleOutputInterface. Checking the interface alone left every real run
     * writing the advisory to stdout while the unit test above passed.
     *
     * @test
     */
    public function unknown_format_warning_goes_to_stderr_through_an_output_style_wrapper()
    {
        $stderr = new BufferedOutput();
        $console = $this->consoleOutputWithErrorStream($stderr);
        $style = new OutputStyle(new ArrayInput([]), $console);

        $this->applyFormatTo('csv', $style);

        $this->assertStringContainsString("Unknown format 'csv'", $stderr->fetch());
        $this->assertStringNotContainsString('Unknown format', $console->fetch());
    }

    /** @test A plain buffer has no error stream: the advisory still surfaces, it does not vanish */
    public function unknown_format_warning_falls_back_to_the_only_stream_available()
    {
        $output = new BufferedOutput();

        $this->applyFormatTo('csv', $output);

        $this->assertStringContainsString("Unknown format 'csv'", $output->fetch());
    }

    // ---- handler selection ----

    /**
     * @test
     * @dataProvider handlerSelectionCases
     */
    public function it_selects_the_handler_per_format_and_concurrency(
        string $format,
        int $processes,
        int $jobCount,
        string $expectedHandler
    ): void {
        $handler = $this->applyFormat($format, $processes, $jobCount)['handler'];

        $this->assertInstanceOf($expectedHandler, $handler);
    }

    /**
     * @return array<string, array{0:string,1:int,2:int,3:string}>
     */
    public function handlerSelectionCases(): array
    {
        return [
            'clean-stdout json → Progress'                  => ['json', 8, 8, ProgressOutputHandler::class],
            'clean-stdout sarif → Progress'                 => ['sarif', 8, 8, ProgressOutputHandler::class],
            'clean-stdout claude-code → Progress'           => ['claude-code', 8, 8, ProgressOutputHandler::class],
            'clean-stdout agent-hook → Progress'            => ['agent-hook', 8, 8, ProgressOutputHandler::class],
            'text · processes=1 (boundary) → Streaming'     => ['text', 1, 8, StreamingTextOutputHandler::class],
            'text · jobs=1 (boundary) → Streaming'          => ['text', 8, 1, StreamingTextOutputHandler::class],
            'text · parallel (8 proc, 8 jobs) → Dashboard'  => ['text', 8, 8, DashboardOutputHandler::class],
        ];
    }

    // ---- tool-JSON (structured) flag ----

    /**
     * @test
     * @dataProvider structuredFlagCases
     *
     * @param array<string,string> $configReports
     * @param array<string,string> $cliReports
     */
    public function it_forces_tool_json_output_only_for_codeclimate_and_sarif(
        string $format,
        bool $expected,
        array $configReports = [],
        bool $noReports = false,
        array $cliReports = []
    ): void {
        $structured = $this->applyFormat($format, 8, 8, true, $configReports, $noReports, $cliReports)['structured'];

        // The renderer only calls setStructuredFormat(true) when tool-JSON is needed.
        $this->assertSame($expected, (bool) $structured);
    }

    /**
     * @return array<string, array{0:string,1:bool,2?:array<string,string>,3?:bool,4?:array<string,string>}>
     */
    public function structuredFlagCases(): array
    {
        return [
            'codeclimate → tool JSON on' => ['codeclimate', true],
            'sarif → tool JSON on'       => ['sarif', true],
            'json → off'                 => ['json', false],
            'text → off'                 => ['text', false],
            // A report file needs it whatever goes to stdout.
            'text · reports.codeclimate → on'                 => ['text', true, ['codeclimate' => 'r.json']],
            'text · reports.sarif → on'                       => ['text', true, ['sarif' => 'r.sarif']],
            'text · reports.junit → off'                      => ['text', false, ['junit' => 'r.xml']],
            'text · reports.codeclimate, --no-reports → off'  => ['text', false, ['codeclimate' => 'r.json'], true],
            'text · --report-codeclimate → on'                => ['text', true, [], false, ['codeclimate' => 'r.json']],
            'text · --report-sarif, --no-reports → on'        => ['text', true, [], true, ['sarif' => 'r.sarif']],
            'json · reports.codeclimate → on'                 => ['json', true, ['codeclimate' => 'r.json']],
            // The agent reads what each job says, and its run writes no report.
            'agent-hook · reports.sarif → off'                => ['agent-hook', false, ['sarif' => 'r.sarif']],
            'claude-code · --report-codeclimate → off'        => ['claude-code', false, [], false, ['codeclimate' => 'r.json']],
        ];
    }

    // ---- CI decorator wrapping ----

    /** @test */
    public function text_handler_is_not_wrapped_outside_ci()
    {
        $handler = $this->applyFormat('text', 1, 1, true)['handler'];

        $this->assertNotInstanceOf(GitLabCIDecorator::class, $handler);
        $this->assertNotInstanceOf(GitHubActionsDecorator::class, $handler);
        $this->assertInstanceOf(StreamingTextOutputHandler::class, $handler);
    }

    /** @test */
    public function text_handler_is_wrapped_by_gitlab_decorator_under_gitlab_ci()
    {
        putenv('GITLAB_CI=true');

        $handler = $this->applyFormat('text', 1, 1, false)['handler'];

        $this->assertInstanceOf(GitLabCIDecorator::class, $handler);
    }

    /** @test */
    public function text_handler_is_wrapped_by_github_decorator_under_github_actions()
    {
        putenv('GITHUB_ACTIONS=true');

        $handler = $this->applyFormat('text', 1, 1, false)['handler'];

        $this->assertInstanceOf(GitHubActionsDecorator::class, $handler);
    }

    /** @test */
    public function no_ci_flag_disables_the_decorator_even_under_ci()
    {
        putenv('GITLAB_CI=true');

        $handler = $this->applyFormat('text', 1, 1, true)['handler'];

        $this->assertNotInstanceOf(GitLabCIDecorator::class, $handler);
    }

    /** @test */
    public function clean_stdout_handler_is_never_wrapped_even_under_ci()
    {
        putenv('GITLAB_CI=true');

        $handler = $this->applyFormat('json', 8, 8, false)['handler'];

        $this->assertInstanceOf(ProgressOutputHandler::class, $handler);
    }

    /**
     * `--no-ansi` and `NO_COLOR` reach the progress lines of the formats that
     * keep stdout clean (`OK phpstan_src (2.1s) [1/6]` on stderr).
     *
     * @test
     * @dataProvider progressColorCases
     */
    public function the_progress_handler_of_a_clean_stdout_format_is_colored_unless_color_is_off(bool $noColor): void
    {
        $executor = $this->createMock(FlowExecutor::class);
        $executor->expects($this->once())->method('setOutputHandler')
            ->with($this->equalTo(new ProgressOutputHandler(null, true, !$noColor)));
        $options = new RenderOptions('json', null, true, true, true, []);
        $options->noColor = $noColor;

        (new FlowResultRenderer(new Container()))->applyFormat($executor, null, $options, new BufferedOutput());
    }

    /** @return array<string, array{0: bool}> */
    public function progressColorCases(): array
    {
        return [
            'color on'  => [false],
            'color off' => [true],
        ];
    }

    /**
     * Run applyFormat and report whether the output stream was forced-decorated.
     */
    private function decoratedAfterApplyFormat(bool $noCI): bool
    {
        $executor = $this->createMock(FlowExecutor::class);
        $planOptions = $this->createMock(OptionsConfiguration::class);
        $planOptions->method('getProcesses')->willReturn(1);
        $planOptions->method('getReports')->willReturn([]);
        $plan = $this->createMock(FlowPlan::class);
        $plan->method('getOptions')->willReturn($planOptions);
        $plan->method('getJobs')->willReturn(['job']);

        $output = new BufferedOutput();
        $output->setDecorated(false);
        $options = new RenderOptions('text', null, true, $noCI, false, []);

        (new FlowResultRenderer(new Container()))->applyFormat($executor, $plan, $options, $output);

        return $output->isDecorated();
    }

    /**
     * @test
     * Under CI, the renderer forces ANSI decoration on so warning colours reach
     * the CI log. Kills L201 MethodCallRemoval on `$output->setDecorated(true)`
     * (without it decoration stays off) and L201 TrueValue `true`→`false`
     * (the mutant explicitly disables it). The existing CI tests only assert the
     * DECORATOR class chosen, never the stream's decorated flag.
     */
    public function ci_environment_forces_output_decoration_on(): void
    {
        putenv('GITLAB_CI=true');

        $this->assertTrue($this->decoratedAfterApplyFormat(false));
    }

    /**
     * @test
     * The `--no-ci` flag short-circuits CI decoration forcing. Kills L196
     * ReturnRemoval on the `if ($options->noCI) return;` guard: without the
     * early return the method proceeds and would force decoration on even though
     * the operator opted out.
     */
    public function no_ci_flag_prevents_forced_decoration_under_ci(): void
    {
        putenv('GITLAB_CI=true');

        $this->assertFalse($this->decoratedAfterApplyFormat(true));
    }

    // ---- monitor report: never on a stdout that carries a payload ----

    /**
     * @test
     * @dataProvider monitorReportChannels
     *
     * `--monitor` asks for a line of text. Under a format whose stdout is one
     * parseable document that line goes to stderr: appended after the payload
     * it turned `--format=json --monitor` into something no parser accepts.
     */
    public function monitor_report_keeps_out_of_a_stdout_that_carries_a_payload(string $format, bool $onStdout): void
    {
        $stderr = new BufferedOutput();
        $stdout = $this->consoleOutputWithErrorStream($stderr);

        (new FlowResultRenderer(new Container()))->renderMonitorReport(
            new FlowResult('qa', [], '1s', 3, 8),
            new RenderOptions($format, null, true, true, false, []),
            $stdout
        );

        $report = "\nThread monitor: peak ~3 threads (budget: 8)\n";
        $this->assertSame($onStdout ? $report : '', $this->lf($stdout->fetch()));
        $this->assertSame($onStdout ? '' : $report, $this->lf($stderr->fetch()));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public function monitorReportChannels(): array
    {
        return [
            'no format (text)'            => ['', true],
            'text'                        => ['text', true],
            'unknown format (falls back to text)' => ['csv', true],
            'json'                        => ['json', false],
            'junit'                       => ['junit', false],
            'sarif'                       => ['sarif', false],
            'codeclimate'                 => ['codeclimate', false],
            'agent-hook'                  => ['agent-hook', false],
            'claude-code'                 => ['claude-code', false],
        ];
    }

    /**
     * @test A stream with no error side (a plain buffer) still gets the report:
     *       dropping it would lose what `--monitor` asked for.
     */
    public function monitor_report_stays_on_a_stream_that_has_no_error_side(): void
    {
        $output = new BufferedOutput();

        (new FlowResultRenderer(new Container()))->renderMonitorReport(
            new FlowResult('qa', [], '1s', 3, 8),
            new RenderOptions('json', null, true, true, false, []),
            $output
        );

        $this->assertStringContainsString('Thread monitor: peak ~3 threads (budget: 8)', $output->fetch());
    }

    /**
     * @test
     * @dataProvider peakAgainstBudget
     * The warning fires only when the estimated peak goes past the budget;
     * reaching it exactly is the pool working as configured.
     */
    public function monitor_report_warns_only_when_the_peak_exceeds_the_budget(int $peak, string $expected): void
    {
        $output = new BufferedOutput();

        (new FlowResultRenderer(new Container()))->renderMonitorReport(
            new FlowResult('qa', [], '1s', $peak, 8),
            new RenderOptions('text', null, true, true, false, []),
            $output
        );

        $this->assertSame($expected, $this->lf($output->fetch()));
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public function peakAgainstBudget(): array
    {
        return [
            'peak < budget'  => [7, "\nThread monitor: peak ~7 threads (budget: 8)\n"],
            'peak == budget' => [8, "\nThread monitor: peak ~8 threads (budget: 8)\n"],
            'peak > budget'  => [9, "\nThread monitor: peak ~9 threads (budget: 8)\n"
                . "  Warning: estimated peak (9) exceeded budget (8). Consider reducing 'processes' or tool parallelism.\n"
            ],
        ];
    }

    // ---- renderFormattedResult dispatch ----

    private function successResult(): FlowResult
    {
        return new FlowResult('qa', [
            new JobResult('phpstan_src', true, '', '1s', false, null, 'phpstan', 0, ['src']),
        ], '1s');
    }

    private function failureResult(): FlowResult
    {
        return new FlowResult('qa', [
            new JobResult('phpstan_src', false, 'boom', '1s', false, null, 'phpstan', 1, ['src']),
        ], '1s');
    }

    private function render(FlowResult $result, string $format): RoutingBufferedOutput
    {
        $output = new RoutingBufferedOutput();
        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $result,
            null,
            new RenderOptions($format, null, true, true, false, []),
            $output
        );
        return $output;
    }

    /**
     * @test
     * @dataProvider agentHookSpellings
     */
    public function agent_hook_format_is_silent_on_success(string $format)
    {
        $output = $this->render($this->successResult(), $format);

        $this->assertSame([], $output->lines);
    }

    /**
     * The exact line, not "something was written": a spelling the renderer does
     * not recognise falls through to the text summary, which also writes lines.
     *
     * @test
     * @dataProvider agentHookSpellings
     */
    public function agent_hook_format_emits_a_block_payload_on_failure(string $format)
    {
        $output = $this->render($this->failureResult(), $format);

        $this->assertSame(['{"decision":"block","reason":"## phpstan_src\\nboom"}'], $output->lines);
    }

    /**
     * The renderer is the only thing between the parsed flag and the formatter:
     * if it drops the event, `--hook-event=pre-tool-use` prints the Stop shape.
     *
     * @test
     */
    public function agent_hook_format_hands_the_hook_event_to_the_formatter()
    {
        $output = new RoutingBufferedOutput();
        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $this->failureResult(),
            null,
            new RenderOptions('agent-hook', null, true, true, false, [], false, RenderOptions::STATS_SORT_EXEC, 'pre-tool-use'),
            $output
        );

        $this->assertSame(
            ['{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny",'
                . '"permissionDecisionReason":"## phpstan_src\\nboom"}}'
            ],
            $output->lines
        );
    }

    /** @return array<string, array{0: string}> */
    public function agentHookSpellings(): array
    {
        return [
            'documented name' => ['agent-hook'],
            'original name'   => ['claude-code'],
        ];
    }

    /** @test */
    public function text_format_renders_the_results_summary_line()
    {
        $output = $this->render($this->successResult(), 'text');

        $this->assertStringStartsWith('Results: 1/1 passed in 1s', $output->lines[0]);
    }

    /** @test */
    public function json_format_writes_a_decodable_structured_payload()
    {
        $output = $this->render($this->successResult(), 'json');

        $payload = implode("\n", $output->lines);
        $decoded = json_decode($payload, true);
        $this->assertIsArray($decoded);
        $this->assertSame('qa', $decoded['flow']);
    }

    // ---- the payload on stdout is data, not console markup ----

    /**
     * What a tool prints can read like console markup (`<info>`, `<fg=red>`) or
     * carry an escaped angle bracket (`Foo\<T\>`, a regex `/\<\?php/`). Written
     * as a console message the first lost its tags and the second its
     * backslash, which inside a JSON string is an illegal escape: stdout was
     * no longer the document the formatter built.
     */
    private const TOOL_OUTPUT_THAT_READS_LIKE_MARKUP =
        "<info>verde</info> <error>rojo</error> <fg=red>x</> Foo\\Bar\\<T\\> /\\<\\?php/";

    private function failureWithMarkupInItsOutput(): FlowResult
    {
        return new FlowResult('qa', [
            new JobResult('lint', false, self::TOOL_OUTPUT_THAT_READS_LIKE_MARKUP, '1s', false, null, 'custom', 1, ['src']),
        ], '1s');
    }

    private function payloadTheFormatterBuilds(string $format, FlowResult $result): string
    {
        if (in_array($format, ['agent-hook', 'claude-code'], true)) {
            return (new ClaudeCodeResultFormatter())->format($result);
        }

        return (new FlowResultRenderer(new Container()))->formatterFor($format)->format($result);
    }

    /**
     * @test
     * @dataProvider formatsWithAPayloadOnStdout
     */
    public function the_payload_reaches_stdout_exactly_as_the_formatter_built_it(string $format): void
    {
        $result = $this->failureWithMarkupInItsOutput();
        $output = new BufferedOutput();

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $result,
            null,
            new RenderOptions($format, null, true, true, false, []),
            $output
        );

        $this->assertSame($this->payloadTheFormatterBuilds($format, $result) . "\n", $this->lf($output->fetch()));
    }

    /**
     * `-q` silences messages. The payload is what the command was run for: a
     * quiet `--format=agent-hook` printed nothing and exited 0, so the hook
     * never blocked.
     *
     * @test
     * @dataProvider formatsWithAPayloadOnStdout
     */
    public function the_payload_is_written_on_a_quiet_stream(string $format): void
    {
        $result = $this->failureWithMarkupInItsOutput();
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $result,
            null,
            new RenderOptions($format, null, true, true, false, []),
            $output
        );

        $this->assertSame($this->payloadTheFormatterBuilds($format, $result) . "\n", $this->lf($output->fetch()));
    }

    /** @return array<string, array{0: string}> */
    public function formatsWithAPayloadOnStdout(): array
    {
        return [
            'agent-hook'  => ['agent-hook'],
            'claude-code' => ['claude-code'],
            'json'        => ['json'],
            'junit'       => ['junit'],
            'sarif'       => ['sarif'],
            'codeclimate' => ['codeclimate'],
        ];
    }

    /** @test A quiet text run stays quiet: only a payload is exempt. */
    public function the_text_summary_is_not_written_on_a_quiet_stream(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $this->failureResult(),
            null,
            new RenderOptions('text', null, true, true, false, []),
            $output
        );

        $this->assertSame('', $output->fetch());
    }

    // ---- collectReportTargets: precedencia CLI vs config vs --no-reports ----

    /**
     * @test
     * @dataProvider reportTargetsCases
     *
     * @param array<string,string> $configReports
     * @param array<string,string> $cliReports
     * @param array<string,string> $expected
     */
    public function it_resolves_report_targets_with_cli_over_config_precedence(
        ?array $configReports,
        bool $noReports,
        array $cliReports,
        array $expected
    ): void {
        $planOptions = $configReports === null
            ? null
            : new OptionsConfiguration(false, 1, null, 'full', '', $configReports);

        $options = new RenderOptions('text', null, $noReports, true, false, $cliReports);

        $targets = (new FlowResultRenderer(new Container()))->collectReportTargets($planOptions, $options);

        $this->assertSame($expected, $targets);
    }

    /**
     * @return array<string, array{0: array<string,string>|null, 1: bool, 2: array<string,string>, 3: array<string,string>}>
     */
    public function reportTargetsCases(): array
    {
        return [
            'config only (reports on)'             => [['json' => 'c.json'], false, [], ['json' => 'c.json']],
            '--no-reports drops config'            => [['json' => 'c.json'], true, [], []],
            'null plan options, no cli'            => [null, false, [], []],
            'cli overrides config same format'     => [['json' => 'c.json'], false, ['json' => 'cli.json'], ['json' => 'cli.json']],
            'cli overrides config only in its own' => [
                ['junit' => 'c.xml', 'sarif' => 'c.sarif'], false, ['sarif' => 'cli.sarif'], ['junit' => 'c.xml', 'sarif' => 'cli.sarif'],
            ],
            'cli adds when config empty'           => [[], false, ['sarif' => 's.sarif'], ['sarif' => 's.sarif']],
            'empty cli value is skipped'           => [[], false, ['json' => ''], []],
            // `json` precedes `sarif` in OutputFormats::STRUCTURED, so a lone
            // empty value cannot tell `continue` from `break`: the skipped
            // format has to be followed by one that must still be collected.
            'empty cli value skips only itself'    => [[], false, ['json' => '', 'sarif' => 's.sarif'], ['sarif' => 's.sarif']],
            '--no-reports keeps cli (no-coverage)' => [['json' => 'c.json'], true, ['sarif' => 's.sarif'], ['sarif' => 's.sarif']],
        ];
    }

    // ---- text summary: threshold / budget notices (exact lines) ----

    /**
     * @param int $threshold JobResult::THRESHOLD_*
     */
    private function jobWithTimeThreshold(
        bool $success,
        ?int $exitCode,
        int $threshold,
        float $duration,
        ?int $warnAfter,
        ?int $failAfter
    ): JobResult {
        return new JobResult(
            'slow',
            $success,
            '',
            '1s',
            false,
            null,
            'phpstan',
            $exitCode,
            [],
            false,
            null,
            null,
            null,
            $duration,
            $threshold,
            null,
            $warnAfter,
            $failAfter
        );
    }

    /** @test */
    public function per_job_time_threshold_warning_renders_a_yellow_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_WARNED, 12.0, 10, null);

        $lines = $this->render(new FlowResult('qa', [$job], '1s'), 'text')->lines;

        $this->assertContains(
            "<fg=yellow>⚠ Job 'slow' exceeded time threshold (took 12.0s, warn-after 10s)</>",
            $lines
        );
    }

    /** @test */
    public function per_job_time_threshold_failure_renders_a_red_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_FAILED, 25.0, 10, 20);

        $lines = $this->render(new FlowResult('qa', [$job], '1s'), 'text')->lines;

        $this->assertContains(
            "<fg=red>✗ Job 'slow' exceeded time threshold (took 25.0s, fail-after 20s)</>",
            $lines
        );
    }

    /** @test */
    public function a_failed_job_that_also_breached_the_threshold_gets_an_indented_secondary_line()
    {
        $job = $this->jobWithTimeThreshold(false, 1, JobResult::THRESHOLD_WARNED, 12.0, 10, null);

        $lines = $this->render(new FlowResult('qa', [$job], '1s'), 'text')->lines;

        $this->assertContains(
            "   <fg=yellow>↳ also exceeded time threshold (took 12.0s, warn-after 10s)</>",
            $lines
        );
    }

    /**
     * @test
     * @dataProvider secondaryThresholdLineCases
     *
     * Decision table for the "secondary (indented) vs primary" branch at
     * FlowResultRenderer:435, whose guard is
     *   !isSuccess && exitCode !== null && exitCode !== 0
     * The indented "↳ also exceeded" line is reserved for a REAL tool failure
     * (non-zero exit) that ALSO breached the threshold. Every other threshold
     * notice must be the standalone primary line. Asserting the presence of one
     * line AND the absence of the other kills:
     *   - L435 LogicalAnd `&&`→`||` (both operators): a success-with-nonzero-exit
     *     or a failure-with-null-exit would wrongly take the secondary branch.
     *   - L435 `!== 0`→`!== -1` (DecrementInteger): a failure with exitCode 0
     *     would wrongly take the secondary branch.
     *   - L437 ReturnRemoval: a real KO would emit BOTH the secondary and the
     *     primary line (the absence assert catches the duplicate).
     *
     * @param bool     $success
     * @param int|null $exitCode
     */
    public function secondary_threshold_line_only_for_real_ko_with_nonzero_exit(
        bool $success,
        ?int $exitCode,
        bool $expectSecondary
    ): void {
        $job = $this->jobWithTimeThreshold($success, $exitCode, JobResult::THRESHOLD_WARNED, 12.0, 10, null);

        $lines = $this->render(new FlowResult('qa', [$job], '1s'), 'text')->lines;

        $secondary = "   <fg=yellow>↳ also exceeded time threshold (took 12.0s, warn-after 10s)</>";
        $primary    = "<fg=yellow>⚠ Job 'slow' exceeded time threshold (took 12.0s, warn-after 10s)</>";

        if ($expectSecondary) {
            $this->assertContains($secondary, $lines, 'real KO must show the indented secondary line');
            $this->assertNotContains($primary, $lines, 'real KO must NOT also show the primary line (L437 return)');
        } else {
            $this->assertContains($primary, $lines, 'non-(KO+nonzero) threshold must show the primary line');
            $this->assertNotContains($secondary, $lines, 'only a real KO with nonzero exit gets the secondary line');
        }
    }

    /**
     * @return array<string, array{0: bool, 1: int|null, 2: bool}>
     */
    public function secondaryThresholdLineCases(): array
    {
        return [
            // isSuccess, exitCode, expectSecondary
            'real KO nonzero exit → secondary'        => [false, 1, true],
            'failed but exit 0 → primary (kills !==-1)' => [false, 0, false],
            'failed but null exit → primary (kills &&)' => [false, null, false],
            'success + warned → primary'               => [true, 0, false],
        ];
    }

    /** @test */
    public function flow_time_budget_warning_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_NONE, 0.0, null, null);
        $tb = new TimeBudgetState(10, 30, 12.0, true, false);

        $lines = $this->render(
            new FlowResult('qa', [$job], '1s', 0, 0, 'full', null, null, null, $tb),
            'text'
        )->lines;

        $this->assertContains(
            '<fg=yellow>⚠ Flow time-budget warning: total job time 12.0s exceeded warn-after (10s)</>',
            $lines
        );
    }

    /** @test */
    public function flow_time_budget_exceeded_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_NONE, 0.0, null, null);
        $tb = new TimeBudgetState(10, 20, 35.0, true, true);

        $lines = $this->render(
            new FlowResult('qa', [$job], '1s', 0, 0, 'full', null, null, null, $tb),
            'text'
        )->lines;

        $this->assertContains(
            '<fg=red>✗ Flow time-budget exceeded: total job time 35.0s, limit 20s</>',
            $lines
        );
    }

    /** @test */
    public function flow_memory_budget_warning_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_NONE, 0.0, null, null);
        $result = new FlowResult('qa', [$job], '1s');
        $result->setMemoryBudgetState(new MemoryBudgetState(3000, 5000, 3500, 1.0, [], true, false));

        $lines = $this->render($result, 'text')->lines;

        $this->assertContains(
            '<fg=yellow>⚠ Flow memory-budget warning: peak 3500 MB exceeded warn-above (3000 MB)</>',
            $lines
        );
    }

    /** @test */
    public function flow_memory_budget_exceeded_notice()
    {
        $job = $this->jobWithTimeThreshold(true, 0, JobResult::THRESHOLD_NONE, 0.0, null, null);
        $result = new FlowResult('qa', [$job], '1s');
        $result->setMemoryBudgetState(new MemoryBudgetState(3000, 5000, 5400, 1.0, [], true, true));

        $lines = $this->render($result, 'text')->lines;

        $this->assertContains(
            '<fg=red>✗ Flow memory-budget exceeded: peak 5400 MB, limit 5000 MB</>',
            $lines
        );
    }

    // ---- report file writing + --output + --no-reports ----

    /** @var string[] */
    private array $tmpFiles = [];

    private function tmpPath(string $ext): string
    {
        $path = sys_get_temp_dir() . '/ghtest_' . bin2hex(random_bytes(6)) . '.' . $ext;
        $this->tmpFiles[] = $path;
        return $path;
    }

    protected function tearDownTmp(): void
    {
        foreach ($this->tmpFiles as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        $this->tmpFiles = [];
    }

    /**
     * @test
     * @dataProvider ciSummarySectionCases
     *
     * The GitLab "Summary" collapsible wraps the final results table so it is
     * not swallowed by whichever per-job section happened to be open last.
     * It is emitted with a bare `echo`, and nothing exercised it: both the
     * `--no-ci` guard and the environment guard could be removed without a
     * single test noticing.
     */
    public function text_summary_is_wrapped_in_a_gitlab_section_unless_ci_decoration_is_off(
        bool $underGitlab,
        bool $noCI,
        bool $expectSection
    ): void {
        if ($underGitlab) {
            putenv('GITLAB_CI=true');
        }

        ob_start();
        try {
            (new FlowResultRenderer(new Container()))->renderFormattedResult(
                $this->successResult(),
                null,
                new RenderOptions('text', null, true, $noCI, false, []),
                new RoutingBufferedOutput()
            );
        } finally {
            $echoed = (string) ob_get_clean();
        }

        if ($expectSection) {
            $this->assertMatchesRegularExpression('/\033\[0Ksection_start:\d+:alfil_summary\[collapsed=false\]/', $echoed);
            $this->assertMatchesRegularExpression('/\033\[0Ksection_end:\d+:alfil_summary/', $echoed);
            return;
        }

        $this->assertStringNotContainsString('alfil_summary', $echoed);
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: bool}>
     */
    public function ciSummarySectionCases(): array
    {
        return [
            // under GitLab, --no-ci, section emitted
            'gitlab without --no-ci'  => [true, false, true],
            'gitlab with --no-ci'     => [true, true, false],
            'outside gitlab'          => [false, false, false],
        ];
    }

    /** @test */
    public function it_writes_a_report_file_for_a_cli_report_target_and_notifies()
    {
        $path = $this->tmpPath('json');
        $output = new RoutingBufferedOutput();

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $this->successResult(),
            null,
            new RenderOptions('json', null, false, true, false, ['json' => $path]),
            $output
        );

        $this->assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertSame('qa', $decoded['flow']);
        $this->assertContains("Report written to: $path", $output->infos);

        $this->tearDownTmp();
    }

    /** @test */
    public function output_path_writes_the_structured_payload_to_file_not_stdout()
    {
        $path = $this->tmpPath('json');
        $output = new RoutingBufferedOutput();

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $this->successResult(),
            null,
            new RenderOptions('json', $path, false, true, false, []),
            $output
        );

        $this->assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertSame('qa', $decoded['flow']);
        // stdout payload suppressed; only the "Report written to:" notice is emitted.
        $this->assertSame([], $output->lines);
        $this->assertContains("Report written to: $path", $output->infos);

        $this->tearDownTmp();
    }

    /** @test */
    public function no_reports_skips_config_declared_report_files()
    {
        $path = $this->tmpPath('json');
        $planOptions = new OptionsConfiguration(false, 1, null, 'full', '', ['json' => $path]);
        $output = new RoutingBufferedOutput();

        (new FlowResultRenderer(new Container()))->renderFormattedResult(
            $this->successResult(),
            $planOptions,
            new RenderOptions('text', null, true, true, false, []),
            $output
        );

        $this->assertFileDoesNotExist($path);
        $this->assertSame([], $output->infos);
    }
}
