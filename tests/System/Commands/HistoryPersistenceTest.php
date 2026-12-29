<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\History\RunHistoryStore;
use Wtyd\Alfil\Utils\Storage;

/**
 * FEAT-5 · persistence activation factor table (--save-history × history-size ×
 * dry-run) exercised end-to-end through `flow`. Asserts whether a run lands
 * under .alfil/history/.
 */
class HistoryPersistenceTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
    }

    /**
     * @param array<string, mixed> $globalOptions
     */
    private function buildConfig(array $globalOptions = []): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['ok']]])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']]);

        if ($globalOptions !== []) {
            $this->configurationFileBuilder->setV3GlobalOptions($globalOptions);
        }

        $this->configurationFileBuilder->buildInFileSystem();
    }

    private function historyCount(): int
    {
        return count($this->keptRuns());
    }

    /**
     * @return string[]
     */
    private function keptRuns(): array
    {
        // The directory also holds the .gitignore that keeps it out of git.
        return array_values(array_filter(Storage::files(RunHistoryStore::HISTORY_DIR), static function (string $file): bool {
            return substr($file, -5) === '.json';
        }));
    }

    /** @test */
    public function no_flag_and_no_config_does_not_persist(): void
    {
        $this->buildConfig();

        $this->artisan("flow qa --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(0, $this->historyCount());
    }

    /** @test */
    public function history_size_in_config_persists_without_the_flag(): void
    {
        $this->buildConfig(['history-size' => 30]);

        $this->artisan("flow qa --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(1, $this->historyCount());
    }

    /** @test */
    public function save_history_flag_persists_without_config(): void
    {
        $this->buildConfig();

        $this->artisan("flow qa --save-history --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(1, $this->historyCount());
    }

    /**
     * @test
     * `--save-history` with no configured size keeps a window of 100 runs:
     * with 100 older runs on disk, the new one pushes out exactly the oldest.
     */
    public function save_history_flag_without_config_keeps_a_window_of_one_hundred_runs(): void
    {
        $this->buildConfig();
        for ($second = 0; $second < 100; $second++) {
            Storage::put(sprintf('%s/20200101-0000%02d-qa.json', RunHistoryStore::HISTORY_DIR, $second), '{}');
        }

        $this->artisan("flow qa --save-history --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(100, $this->historyCount());
        $this->assertFalse(Storage::exists(RunHistoryStore::HISTORY_DIR . '/20200101-000000-qa.json'));
    }

    /**
     * Per-command variant of `save_history_flag_persists_without_config`:
     * the `flows` runner resolves the default size in its own code path
     * (FlowsRunner:170) — the escaped GreaterThan mutant there broke
     * `--save-history` with no configured history-size ONLY for `flows`.
     *
     * @test
     */
    public function save_history_flag_persists_without_config_in_flows_command(): void
    {
        $this->buildConfig();

        $this->artisan("flows qa --save-history --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(1, $this->historyCount());
    }

    /**
     * @test
     * @dataProvider commandsThatKeepTheirRuns
     */
    public function a_run_that_fails_is_kept_with_its_result(string $command): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['ok', 'ko']], 'lint' => ['jobs' => ['ok']]])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true'], 'ko' => ['type' => 'custom', 'script' => 'false']])
            ->buildInFileSystem();

        $this->artisan("$command --save-history --config=$this->configPath")->assertExitCode(1);

        $this->assertSame(1, $this->historyCount());
        $run = json_decode(Storage::get($this->keptRuns()[0]), true);
        $this->assertSame([false, 1, 1, 0], [$run['success'], $run['passed'], $run['failed'], $run['skipped']]);
    }

    /**
     * @return array<string, array{string}>
     */
    public function commandsThatKeepTheirRuns(): array
    {
        return ['flow' => ['flow qa'], 'flows' => ['flows qa lint']];
    }

    /**
     * The rows of the table of what is kept (tests/Unit/History/factors.md)
     * where the global size and the one of the flow disagree, or the command
     * keeps nothing. The job leaves a mark: nothing kept is not nothing run.
     *
     * @test
     * @dataProvider historySizes
     *
     * @param string[] $kept the flow each kept run is filed under
     */
    public function the_history_size_that_counts_is_the_one_of_the_command(string $command, ?int $global, ?int $ofTheFlow, array $kept): void
    {
        $mark = self::TESTS_PATH . '/ran';
        $flow = ['jobs' => ['ok']] + ($ofTheFlow === null ? [] : ['options' => ['history-size' => $ofTheFlow]]);
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks(['pre-push' => ['qa']])
            ->setV3Flows(['qa' => $flow, 'lint' => $flow])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => "touch $mark"]])
            ->setV3GlobalOptions($global === null ? [] : ['history-size' => $global])
            ->buildInFileSystem();

        $this->artisan("$command --config=$this->configPath")->assertExitCode(0);

        $this->assertFileExists($mark);
        $this->assertSame($kept, preg_replace('/^.*\/\d{8}-\d{6}-(.+)\.json$/', '$1', $this->keptRuns()));
    }

    /**
     * @return array<string, array{string, int|null, int|null, string[]}>
     */
    public function historySizes(): array
    {
        return [
            'flow: its own 0 over a global size'          => ['flow qa', 30, 0, []],
            'flow: its own 0, but --save-history'         => ['flow qa --save-history', 30, 0, ['qa']],
            'flow: its own size and no global one'        => ['flow qa', null, 5, ['qa']],
            'flows: the 0 of each flow is not looked at'  => ['flows qa lint', 30, 0, ['qa+lint']],
            'flows: nor is the size of each flow'         => ['flows qa lint', null, 5, []],
            'job: keeps nothing'                          => ['job ok', 30, null, []],
            'hook:run: keeps nothing'                     => ['hook:run pre-push', 30, null, []],
        ];
    }

    /** @test */
    public function dry_run_never_persists_even_with_flag(): void
    {
        $this->buildConfig(['history-size' => 30]);

        $this->artisan("flow qa --save-history --dry-run --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(0, $this->historyCount());
    }

    /** @test */
    public function persisted_run_is_readable_by_profile_list(): void
    {
        $this->buildConfig();

        $this->artisan("flow qa --save-history --config=$this->configPath")->assertExitCode(0);
        $this->artisan('profile:list qa')
            ->containsStringInOutput('Passed')
            ->assertExitCode(0);
    }

    /**
     * BUG-34: a flow declaring its own options block (for an unrelated key)
     * must still inherit the global history-size per-key.
     *
     * @test
     */
    public function history_size_cascades_to_flow_with_own_options_block(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['options' => ['processes' => 2], 'jobs' => ['ok']]])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']])
            ->setV3GlobalOptions(['history-size' => 30]);
        $this->configurationFileBuilder->buildInFileSystem();

        $this->artisan("flow qa --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(1, $this->historyCount());
    }

    /**
     * BUG-34 as reported in production: declarative meta-flow with its own
     * options block — the aggregate run must persist with the global size.
     *
     * @test
     */
    public function history_size_cascades_to_declarative_meta_flow_with_own_options_block(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows([
                'qa' => ['jobs' => ['ok']],
                'ci' => ['flows' => ['qa'], 'options' => ['processes' => 2]],
            ])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']])
            ->setV3GlobalOptions(['history-size' => 30]);
        $this->configurationFileBuilder->buildInFileSystem();

        $this->artisan("flows ci --config=$this->configPath")->assertExitCode(0);

        $this->assertSame(1, $this->historyCount());
    }

    /**
     * BUG-34: `effectiveOptions` (JSON v2) exposes historySize with its source.
     * Its absence from the trace is what hid the silent reset to 0.
     *
     * @test
     */
    public function effective_options_json_exposes_history_size_with_source(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['options' => ['processes' => 2], 'jobs' => ['ok']]])
            ->setV3Jobs(['ok' => ['type' => 'custom', 'script' => 'true']])
            ->setV3GlobalOptions(['history-size' => 30]);
        $this->configurationFileBuilder->buildInFileSystem();

        $output = $this->runJson("flow qa --format=json --config=$this->configPath");

        $this->assertSame(30, $output['effectiveOptions']['historySize']['value']);
        $this->assertSame('flows.options', $output['effectiveOptions']['historySize']['source']);
    }

    /**
     * Run a command whose stdout is JSON and decode it.
     *
     * @return array<string, mixed>
     */
    private function runJson(string $command): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'historyjson_');
        try {
            $this->artisan(trim("$command --output=$tmp"));
            $payload = (string) file_get_contents($tmp);
            $decoded = json_decode($payload, true);
            $this->assertIsArray($decoded, "Expected JSON output at $tmp, got:\n$payload");
            return $decoded;
        } finally {
            @unlink($tmp);
        }
    }
}
