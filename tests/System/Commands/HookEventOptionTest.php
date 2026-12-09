<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Support\OutsideCiTrait;
use Tests\Utils\TestCase\SystemTestCase;

/**
 * `--hook-event` end to end, on the three execution commands: the option is
 * declared, read and carried to the payload by each of them, and an event that
 * cannot be honoured stops the command before any job runs.
 *
 * Every job leaves a marker file behind, which is how "nothing ran" is told
 * apart from "it ran and the output was lost".
 *
 * Factor table: tests/Unit/Output/factors-agent-hook.md.
 */
class HookEventOptionTest extends SystemTestCase
{
    use OutsideCiTrait;

    private const BLOCK = '{"decision":"block","reason":"## ko\nboom"}';
    private const DENY = '{"hookSpecificOutput":{"hookEventName":"PreToolUse",'
        . '"permissionDecision":"deny","permissionDecisionReason":"## ko\nboom"}}';

    private string $configPath;

    private string $markerPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Whole runs are compared below: on a CI runner each one would carry a
        // diagnostics header with the time and the load of that instant.
        $this->leaveCi();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->markerPath = getcwd() . '/' . self::TESTS_PATH . '/job-ran.marker';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa'      => ['jobs' => ['ko']],
                'green'   => ['jobs' => ['ok']],
            ])
            ->setV3Jobs([
                'ko' => ['type' => 'custom', 'script' => "touch $this->markerPath; echo boom; exit 1"],
                'ok' => ['type' => 'custom', 'script' => "touch $this->markerPath"],
            ])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        $this->returnToCi();

        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider failingRuns
     */
    public function a_failing_run_prints_the_payload_of_the_event(
        string $command,
        string $eventFlag,
        string $expected,
        string $otherShape
    ): void {
        $this->artisan("$command --format=agent-hook $eventFlag --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput($expected)
            ->notContainsStringInOutput($otherShape);

        $this->assertFileExists($this->markerPath, 'the job must have run');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function failingRuns(): array
    {
        $events = [
            'no option'     => ['', self::BLOCK, 'hookSpecificOutput'],
            'empty value'   => ['--hook-event=', self::BLOCK, 'hookSpecificOutput'],
            'stop'          => ['--hook-event=stop', self::BLOCK, 'hookSpecificOutput'],
            'post-tool-use' => ['--hook-event=post-tool-use', self::BLOCK, 'hookSpecificOutput'],
            'pre-tool-use'  => ['--hook-event=pre-tool-use', self::DENY, '"decision"'],
        ];

        $cases = [];
        foreach (['flow' => 'flow qa', 'flows' => 'flows qa green', 'job' => 'job ko'] as $label => $command) {
            foreach ($events as $eventLabel => [$flag, $expected, $otherShape]) {
                $cases["$label · $eventLabel"] = [$command, $flag, $expected, $otherShape];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider passingRuns
     */
    public function a_passing_run_is_silent_under_every_event(string $command, string $event): void
    {
        $this->artisan("$command --format=agent-hook --hook-event=$event --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('decision')
            ->notContainsStringInOutput('hookSpecificOutput');

        $this->assertFileExists($this->markerPath, 'the job must have run');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function passingRuns(): array
    {
        $cases = [];
        foreach (['flow' => 'flow green', 'flows' => 'flows green', 'job' => 'job ok'] as $label => $command) {
            foreach (['stop', 'pre-tool-use', 'post-tool-use'] as $event) {
                $cases["$label · $event"] = [$command, $event];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commands
     *
     * Explicit `stop`, and an empty value, are the run nobody passed the option
     * to: same bytes, same exit code. That is what keeps every hook written
     * before the option existed working unchanged.
     */
    public function stop_and_an_empty_value_are_the_same_run_as_no_option(string $command): void
    {
        $withoutOption = $this->capture("$command --format=agent-hook --show-progress");

        $this->assertSame($withoutOption, $this->capture("$command --format=agent-hook --show-progress --hook-event=stop"));
        $this->assertSame($withoutOption, $this->capture("$command --format=agent-hook --show-progress --hook-event="));
        $this->assertStringContainsString(self::BLOCK, $withoutOption['output']);
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function a_value_that_is_not_an_event_is_refused_before_any_job_runs(string $command): void
    {
        $this->artisan("$command --format=agent-hook --hook-event=PreToolUse --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("--hook-event expects one of: stop, pre-tool-use, post-tool-use; got 'PreToolUse'.")
            ->notContainsStringInOutput('decision');

        $this->assertFileDoesNotExist($this->markerPath, 'no job may run when the invocation is refused');
    }

    /**
     * @test
     * @dataProvider commandsAndOtherFormats
     *
     * Without this refusal the event would be dropped and the run would print
     * that format's own report: a hook that asked for a PreToolUse payload would
     * get a text summary and an exit 1, with nothing saying why.
     */
    public function an_event_under_another_format_is_refused_before_any_job_runs(string $command, string $formatFlag): void
    {
        $this->artisan("$command $formatFlag --hook-event=pre-tool-use --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('--hook-event only applies to --format=agent-hook.')
            ->notContainsStringInOutput('hookSpecificOutput')
            ->notContainsStringInOutput('Results:');

        $this->assertFileDoesNotExist($this->markerPath, 'no job may run when the invocation is refused');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function commands(): array
    {
        return [
            'flow'  => ['flow qa'],
            'flows' => ['flows qa green'],
            'job'   => ['job ko'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndOtherFormats(): array
    {
        $formats = [
            'no format'        => '',
            'text'             => '--format=text',
            'json'             => '--format=json',
            'near-miss format' => '--format=agent_hook',
        ];

        $cases = [];
        foreach ($this->commands() as $label => [$command]) {
            foreach ($formats as $formatLabel => $flag) {
                $cases["$label · $formatLabel"] = [$command, $flag];
            }
        }

        return $cases;
    }

    /**
     * @return array{output: string, exitCode: int}
     */
    private function capture(string $command): array
    {
        $before = strlen((string) $this->getActualOutput());
        $exitCode = $this->artisan("$command --config=$this->configPath")->run();

        return [
            'output'   => substr((string) $this->getActualOutput(), $before),
            'exitCode' => $exitCode,
        ];
    }
}
