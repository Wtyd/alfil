<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Support\OutsideCiTrait;
use Tests\Utils\TestCase\SystemTestCase;

/**
 * `--format=agent-hook` and `--format=claude-code` are two spellings of one
 * format. The proof is the whole observable run — every byte written and the
 * exit code — compared between the two, on the three execution commands.
 *
 * The fixture is deliberately maximal: two failing jobs whose output carries
 * what the payload has to escape (quotes, a tab, non-ASCII, an ANSI colour), a
 * passing job, a job skipped through `needs`, and the flags the format ignores
 * (`--show-progress`, `--report-json`). A spelling that some branch does not
 * recognise falls back to the text report there, and shows up as a diff
 * without this test having to know which branch it was.
 */
class AgentHookAliasEquivalenceTest extends SystemTestCase
{
    use OutsideCiTrait;

    private string $configPath;

    private string $reportPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Whole runs are compared below: on a CI runner each one would carry a
        // diagnostics header with the time and the load of that instant.
        $this->leaveCi();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->reportPath = getcwd() . '/' . self::TESTS_PATH . '/report.json';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'options' => ['processes' => 1, 'fail-fast' => false],
                'qa'      => [
                    'jobs' => [
                        'ko_quotes',
                        ['job' => 'after_ko', 'needs' => ['ko_quotes']],
                        'ok_job',
                        'ko_ansi',
                    ],
                ],
                'green'   => ['jobs' => ['ok_job']],
            ])
            ->setV3Jobs([
                'ko_quotes' => ['type' => 'custom', 'script' => 'printf \'say "hi"\ttab\ncaña ✗\n\'; exit 1'],
                'after_ko'  => ['type' => 'custom', 'script' => 'echo never'],
                'ok_job'    => ['type' => 'custom', 'script' => 'echo fine'],
                'ko_ansi'   => ['type' => 'custom', 'script' => 'printf \'\033[31mred\033[0m plain\n\' >&2; exit 2'],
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
     * @dataProvider commands
     */
    public function both_spellings_produce_the_same_run(string $command, string $expectedInOutput): void
    {
        $documented = $this->runWithFormat($command, 'agent-hook');
        $original   = $this->runWithFormat($command, 'claude-code');

        $this->assertSame($original, $documented);

        // Two empty runs are also equal. Pin what the original spelling does so
        // the comparison above cannot pass on nothing.
        $this->assertSame(0, $original['exitCode']);
        $this->assertFalse($original['reportWritten'], 'the format is stdout-only: --report-json must be ignored');
        if ($expectedInOutput === '') {
            $this->assertStringNotContainsString('decision', $original['output']);
        } else {
            $this->assertStringContainsString($expectedInOutput, $original['output']);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commands(): array
    {
        $block = '{"decision":"block","reason":"## ko_quotes\nsay \"hi\"\ttab\ncaña ✗';

        return [
            'flow · failing'   => ['flow qa', $block . '\n\n## ko_ansi\nred plain"}'],
            'flows · failing'  => ['flows qa green', $block . '\n\n## ko_ansi\nred plain"}'],
            'job · failing'    => ['job ko_quotes', $block . '"}'],
            'flow · passing'   => ['flow green', ''],
            'flows · passing'  => ['flows green', ''],
            'job · passing'    => ['job ok_job', ''],
        ];
    }

    /**
     * @test
     * @dataProvider spellings
     *
     * `--repeat` refuses every format that describes a single run, and names the
     * one the user typed — never the other spelling.
     */
    public function repeat_refuses_the_format_under_the_name_that_was_typed(string $format): void
    {
        $this->artisan("flow qa --repeat=2 --format=$format --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("--format=$format describes a single run and cannot be used with --repeat. Use text or json.");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function spellings(): array
    {
        return [
            'documented name' => ['agent-hook'],
            'original name'   => ['claude-code'],
        ];
    }

    /**
     * @test
     * @dataProvider nearMisses
     *
     * A near miss is an unknown format, not the alias: it must not inherit the
     * always-exit-0 contract, or a typo would turn every failure into a silent pass.
     */
    public function a_near_miss_is_an_unknown_format_and_keeps_the_failing_exit_code(string $format): void
    {
        $this->artisan("flow qa --format=$format --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("Unknown format '$format'. Using text output.")
            ->notContainsStringInOutput('"decision"');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function nearMisses(): array
    {
        return [
            'upper case'   => ['Agent-Hook'],
            'underscore'   => ['agent_hook'],
            'no separator' => ['agenthook'],
            'prefix'       => ['claude'],
        ];
    }

    /**
     * Run the command with the given format and return everything observable:
     * the bytes it wrote, its exit code, and whether a report file appeared.
     *
     * @return array{output: string, exitCode: int, reportWritten: bool}
     */
    private function runWithFormat(string $command, string $format): array
    {
        @unlink($this->reportPath);
        $before = strlen((string) $this->getActualOutput());

        $exitCode = $this->artisan(
            "$command --format=$format --show-progress --report-json=$this->reportPath --config=$this->configPath"
        )->run();

        $output = substr((string) $this->getActualOutput(), $before);

        return [
            'output'        => $output,
            'exitCode'      => $exitCode,
            'reportWritten' => file_exists($this->reportPath),
        ];
    }
}
