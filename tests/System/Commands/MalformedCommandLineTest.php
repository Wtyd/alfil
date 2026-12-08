<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

/**
 * `flow`, `flows` and `job` keep Symfony's input validation switched off (job
 * forwards whatever follows `--` to the tool). Symfony still parses the line,
 * stops at the first token it cannot bind, and the commands used to carry on
 * with whatever had been read so far: `--dry-run=1` ran the flow for real, and
 * anything typed after the offending token, `--config` included, was dropped.
 *
 * Invariant: a command line that does not bind to the command is refused, and
 * no job runs. Factor table: tests/System/Commands/factors-malformed-command-line.md.
 *
 * The flow and the job are named so that they do not exist in this project's
 * own configuration: where `--config` is dropped, the command falls back to
 * the default lookup, and it must find nothing it could run.
 */
class MalformedCommandLineTest extends SystemTestCase
{
    private const NO_VALUE = 'option does not accept a value.';
    private const TOO_MANY = 'Too many arguments';

    private string $configPath;

    private string $markerPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->markerPath = getcwd() . '/' . self::TESTS_PATH . '/job-ran.marker';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows([
                'options' => ['processes' => 1],
                'guard'   => ['jobs' => ['witness']],
            ])
            ->setV3Jobs([
                'witness' => ['type' => 'custom', 'script' => "touch $this->markerPath"],
            ])
            ->buildInFileSystem();
    }

    /**
     * @test
     * @dataProvider malformedLines
     */
    public function a_line_that_does_not_bind_is_refused_before_any_job_runs(string $line, string $expectedError): void
    {
        $this->artisan(str_replace('{config}', "--config=$this->configPath", $line))
            ->assertExitCode(1)
            ->containsStringInOutput($expectedError);

        $this->assertFileDoesNotExist($this->markerPath, 'no job may run on a command line that was not understood');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function malformedLines(): array
    {
        $commands = ['flow' => 'flow guard', 'flows' => 'flows guard', 'job' => 'job witness'];

        // token => expected error. `--fail-fast` and `--dry-run` are flags on the three commands.
        $offenders = [
            'flag with a value'              => ['--dry-run=1', '"--dry-run" ' . self::NO_VALUE],
            'flag with the value true'       => ['--fail-fast=true', '"--fail-fast" ' . self::NO_VALUE],
            'flag with the value 0'          => ['--dry-run=0', '"--dry-run" ' . self::NO_VALUE],
            'flag with an empty value'       => ['--dry-run=', '"--dry-run" ' . self::NO_VALUE],
            'new flag with a value'          => ['--hook-input=1', '"--hook-input" ' . self::NO_VALUE],
            'negation with a value'          => ['--no-ansi=1', '"--no-ansi" ' . self::NO_VALUE],
        ];

        $cases = [];
        foreach ($commands as $label => $command) {
            foreach ($offenders as $offenderLabel => [$token, $error]) {
                // First: everything after it used to be dropped, --config included.
                $cases["$label · $offenderLabel · first"] = ["$command $token --format=json {config}", $error];
                $cases["$label · $offenderLabel · middle"] = ["$command {config} $token --format=json", $error];
                // Last: the token itself used to be ignored and the run went ahead.
                $cases["$label · $offenderLabel · last"] = ["$command --format=json {config} $token", $error];
            }
        }

        // An argument the command has no place for. `flows` takes any number of names.
        foreach (['flow' => 'flow guard', 'job' => 'job witness'] as $label => $command) {
            $cases["$label · extra argument · first"] = ["$command extra --format=json {config}", self::TOO_MANY];
            $cases["$label · extra argument · last"] = ["$command --format=json {config} extra", self::TOO_MANY];
            $cases["$label · flag followed by a value"] = ["$command --dry-run 1 --format=json {config}", self::TOO_MANY];
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider wellFormedLines
     *
     * The other half of the table: nothing that binds today may start failing.
     */
    public function a_line_that_binds_still_runs(string $line, bool $runs): void
    {
        $this->artisan(str_replace('{config}', "--config=$this->configPath", $line))
            ->assertExitCode(0);

        $this->assertSame($runs, file_exists($this->markerPath));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public function wellFormedLines(): array
    {
        return [
            'flow · plain'                          => ['flow guard {config}', true],
            'flow · flag'                           => ['flow guard --dry-run {config}', false],
            'flow · flags and values mixed'         => ['flow guard --fail-fast --format=json --processes=2 {config}', true],
            'flow · value option with empty value'  => ['flow guard --format= {config}', true],
            'flow · options before the argument'    => ['flow --fail-fast {config} guard', true],
            'flows · one name'                      => ['flows guard {config}', true],
            'flows · several names'                 => ['flows guard guard --format=json {config}', true],
            'job · plain'                           => ['job witness {config}', true],
            'job · flag'                            => ['job witness --dry-run {config}', false],
            // Global options of the application. `--no-ansi` is the negation of `--ansi`.
            'flow · --no-ansi'                      => ['flow guard --no-ansi {config}', true],
            'flow · --ansi'                         => ['flow guard --ansi {config}', true],
            'flows · --no-ansi'                     => ['flows guard --no-ansi {config}', true],
            'job · --no-ansi'                       => ['job witness --no-ansi {config}', true],
            // What follows `--` belongs to the tool: it is never parsed as ours.
            'job · anything after the separator'    => ['job witness {config} -- --dry-run=1 extra --unknown', true],
        ];
    }
}
