<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Illuminate\Container\Container;
use Tests\Utils\TestCase\UnitTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Concerns\CapturesStdout;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Output\DashboardOutputHandler;
use Wtyd\Alfil\Output\OutputHandler;
use Wtyd\Alfil\Output\RenderOptions;
use Wtyd\Alfil\Output\StreamingTextOutputHandler;

/**
 * A single job in an interactive terminal gets the live dashboard (spinner +
 * timer) instead of the silent streaming handler, so the wait shows progress.
 * Off-TTY (pipe / CI / `--no-ansi`) keeps the streaming handler so logs still
 * receive the tool's incremental output.
 *
 * The factor table this @dataProvider covers (single-job plan, text format):
 *
 * | isDecorated | stdout is tty | handler                     |
 * |-------------|---------------|-----------------------------|
 * | true        | true          | DashboardOutputHandler      |
 * | true        | false         | StreamingTextOutputHandler  | (CI / pipe forced-decorated)
 * | false       | true          | StreamingTextOutputHandler  | (--no-ansi / NO_COLOR on a TTY)
 * | false       | false         | StreamingTextOutputHandler  | (plain pipe)
 *
 * The dashboard is the AND of both factors; every other combination streams.
 */
class FlowResultRendererSingleJobModeTest extends UnitTestCase
{
    use CapturesStdout;

    /**
     * @test
     * @dataProvider singleJobModeMatrix
     */
    function single_job_uses_dashboard_only_in_an_interactive_terminal(
        bool $isDecorated,
        bool $stdoutIsTty,
        string $expectedHandlerClass
    ): void {
        $handler = $this->resolveSingleJobHandler($isDecorated, $stdoutIsTty);

        $this->assertInstanceOf($expectedHandlerClass, $handler);
    }

    /**
     * @test
     * The dashboard picked for a single job in a terminal is the live one: it
     * redraws in place (cursor-up escapes) instead of appending lines.
     */
    function the_single_job_dashboard_in_a_terminal_redraws_in_place(): void
    {
        $handler = $this->resolveSingleJobHandler(true, true);
        $this->assertInstanceOf(DashboardOutputHandler::class, $handler);

        $emitted = $this->captureStdoutRaw(function () use ($handler) {
            $handler->registerJobs(['only']);
            $handler->onJobStart('only');
            $handler->tick();
            $handler->onJobSuccess('only', '1.00s');
        });

        $this->assertMatchesRegularExpression('/\x1b\[\d+A/', $emitted);
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: class-string}>
     */
    public function singleJobModeMatrix(): array
    {
        return [
            'decorated TTY → live dashboard'                  => [true, true, DashboardOutputHandler::class],
            'decorated but not a TTY (CI / pipe) → streaming' => [true, false, StreamingTextOutputHandler::class],
            '--no-ansi / NO_COLOR on a TTY → streaming'       => [false, true, StreamingTextOutputHandler::class],
            'plain pipe → streaming'                          => [false, false, StreamingTextOutputHandler::class],
        ];
    }

    private function resolveSingleJobHandler(bool $isDecorated, bool $stdoutIsTty): OutputHandler
    {
        $options = new RenderOptions('text', null, true, true, false, []);

        $planOptions = $this->createMock(OptionsConfiguration::class);
        $planOptions->method('getProcesses')->willReturn(1);

        $plan = $this->createMock(FlowPlan::class);
        $plan->method('getOptions')->willReturn($planOptions);
        $plan->method('getJobs')->willReturn(['only' => []]); // single job

        $captured = null;
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('setOutputHandler')->willReturnCallback(function ($handler) use (&$captured) {
            $captured = $handler;
        });

        $output = $this->createMock(OutputInterface::class);
        $output->method('isDecorated')->willReturn($isDecorated);

        $renderer = new class (new Container(), $stdoutIsTty) extends \Wtyd\Alfil\Output\FlowResultRenderer {
            private bool $forcedTty;

            public function __construct(Container $container, bool $forcedTty)
            {
                parent::__construct($container);
                $this->forcedTty = $forcedTty;
            }

            protected function stdoutIsTty(): bool
            {
                return $this->forcedTty;
            }
        };

        $renderer->applyFormat($executor, $plan, $options, $output);

        return $captured;
    }
}
