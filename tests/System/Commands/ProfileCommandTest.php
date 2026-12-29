<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\History\RunHistoryStore;
use Wtyd\Alfil\Utils\Storage;

/**
 * FEAT-5 · `profile` command. Covers the filter/metric factor table
 * (tests/Unit/History/factors.md): empty history, single/flat/varied series,
 * metric unavailable without --stats, peak-cores per-job rejection, unknown
 * job, --since/--last edges and option validation.
 */
class ProfileCommandTest extends SystemTestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function seedRun(string $timestamp, string $totalTime, array $extra = []): void
    {
        $payload = array_merge([
            'version'   => 2,
            'flow'      => 'qa',
            'totalTime' => $totalTime,
            'passed'    => 1,
            'failed'    => 0,
            'skipped'   => 0,
            'runtime'   => ['startedAt' => substr($timestamp, 0, 4) . '-' . substr($timestamp, 4, 2) . '-' . substr($timestamp, 6, 2) . 'T10:00:00+00:00'],
            'jobs'      => [],
        ], $extra);

        Storage::put(RunHistoryStore::HISTORY_DIR . "/$timestamp-qa.json", strval(json_encode($payload)));
    }

    /**
     * @return array<string, mixed>
     */
    private function profileJson(string $options = ''): array
    {
        ob_start();
        $this->artisan("profile qa --format=json $options")->assertExitCode(0)->run();
        $output = (string) ob_get_clean();

        $payload = json_decode($output, true);
        $this->assertIsArray($payload, "Expected a JSON object on stdout, got:\n$output");

        return $payload;
    }

    /** @test */
    public function empty_history_reports_no_runs_and_exits_zero(): void
    {
        $this->artisan('profile qa')
            ->containsStringInOutput("No run history for flow 'qa'.")
            ->assertExitCode(0);
    }

    /** @test */
    public function single_run_has_no_trend(): void
    {
        $this->seedRun('20260101-100000', '4.20s');

        $this->artisan('profile qa')
            ->containsStringInOutput('trend: n/a')
            ->assertExitCode(0);
    }

    /** @test */
    public function varied_series_renders_percentiles_and_trend(): void
    {
        $this->seedRun('20260101-100000', '1.00s');
        $this->seedRun('20260102-100000', '2.00s');
        $this->seedRun('20260103-100000', '5.00s');
        $this->seedRun('20260104-100000', '6.00s');

        $this->artisan('profile qa')
            ->containsStringInOutput('min: 1s')
            ->containsStringInOutput('max: 6s')
            ->containsStringInOutput('vs prev 2')
            ->assertExitCode(0);
    }

    /**
     * With twenty-one values the p95 is not the maximum, so each figure is a
     * different run.
     *
     * @test
     */
    public function the_text_report_profiles_a_job_and_counts_the_runs_without_it(): void
    {
        $this->seedRun('20260101-100000', '99.00s', ['jobs' => [['name' => 'other', 'duration' => 99]]]);
        foreach (range(1, 21) as $day) {
            $this->seedRun(sprintf('202602%02d-100000', $day), '99.00s', ['jobs' => [['name' => 'phpstan', 'duration' => $day + 0.5]]]);
        }

        ob_start();
        $this->artisan('profile qa --job=phpstan')->assertExitCode(0)->run();

        $this->assertSame(
            "phpstan · last 21 runs · time\n"
            . "  ▁▁▂▂▂▃▃▃▄▄▅▅▅▆▆▆▇▇▇██\n"
            . "  min: 1.5s · p50: 11.5s · p95: 20.5s · max: 21.5s · trend: ↑ +142.9% vs prev 10\n"
            . "  (1 run(s) excluded: metric not recorded)\n",
            ob_get_clean()
        );
    }

    /**
     * @test
     * @dataProvider trends
     */
    public function the_trend_says_which_way_the_last_half_went(string $before, string $after, string $trend): void
    {
        $this->seedRun('20260101-100000', $before);
        $this->seedRun('20260102-100000', $after);

        $this->artisan('profile qa')
            ->containsStringInOutput(" · trend: $trend\n")
            ->assertExitCode(0);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function trends(): array
    {
        return [
            'up'                            => ['4.00s', '5.00s', '↑ +25.0% vs prev 1'],
            'down'                          => ['10.00s', '5.00s', '↓ -50.0% vs prev 1'],
            'flat'                          => ['3.00s', '3.00s', '→ +0.0% vs prev 1'],
            'up from zero, no percentage'   => ['0.00s', '4.00s', '↑ vs prev 1'],
        ];
    }

    /** @test */
    public function peak_memory_without_stats_reports_unavailable(): void
    {
        $this->seedRun('20260101-100000', '1.00s'); // no stats block

        $this->artisan('profile qa --metric=peak-memory')
            ->containsStringInOutput('not available')
            ->containsStringInOutput('--stats')
            ->assertExitCode(0);
    }

    /** @test */
    public function peak_cores_with_job_is_rejected(): void
    {
        $this->artisan('profile qa --metric=peak-cores --job=phpstan')
            ->containsStringInOutput('flow-level')
            ->assertExitCode(1);
    }

    /** @test */
    public function unknown_job_reports_no_data(): void
    {
        $this->seedRun('20260101-100000', '1.00s', ['jobs' => [['name' => 'phpstan', 'duration' => 1.0]]]);

        $this->artisan('profile qa --job=ghost')
            ->containsStringInOutput("No data for job 'ghost'.")
            ->assertExitCode(0);
    }

    /**
     * Three runs: one with everything, one made without --stats and one in
     * which the job had another name. No figure is repeated, so each value
     * says where it was read from.
     *
     * @test
     * @dataProvider recordedMetrics
     *
     * @param array<int|float> $values
     */
    public function a_metric_is_read_from_the_runs_that_recorded_it(string $options, string $unit, array $values, int $excluded): void
    {
        $stats = static function (int $memory, int $cores): array {
            return ['memory' => ['flowPeak' => ['value' => $memory]], 'cores' => ['flowPeak' => ['value' => $cores]]];
        };
        $job = static function (string $name, float $duration, ?int $memoryPeak): array {
            return [['name' => 'other', 'duration' => 77, 'memoryPeak' => 777], compact('name', 'duration', 'memoryPeak')];
        };
        $this->seedRun('20260101-100000', '10.50s', ['stats' => $stats(300, 4), 'jobs' => $job('phpstan', 1.5, 110)]);
        $this->seedRun('20260102-100000', '11.50s', ['jobs' => $job('phpstan', 2.5, null)]);
        $this->seedRun('20260103-100000', '12.50s', ['stats' => $stats(320, 6), 'jobs' => $job('phpstan-src', 3.5, 130)]);

        $payload = $this->profileJson($options);

        $this->assertSame(
            [$unit, $values, count($values), $excluded],
            [$payload['unit'], $payload['values'], $payload['count'], $payload['excluded']]
        );
    }

    /**
     * @return array<string, array{string, string, array<int|float>, int}>
     */
    public function recordedMetrics(): array
    {
        return [
            'time of the flow: every run'                  => ['', 's', [10.5, 11.5, 12.5], 0],
            'time of a job: the runs that have it'         => ['--job=phpstan', 's', [1.5, 2.5], 1],
            'memory of the flow: the runs with --stats'    => ['--metric=peak-memory', 'MB', [300, 320], 1],
            'memory of a job: the runs with both'          => ['--metric=peak-memory --job=phpstan', 'MB', [110], 2],
            'cores of the flow: the runs with --stats'     => ['--metric=peak-cores', 'cores', [4, 6], 1],
        ];
    }

    /** @test */
    public function since_in_the_future_reports_no_runs_since_date(): void
    {
        $this->seedRun('20260101-100000', '1.00s');

        $this->artisan('profile qa --since=2099-01-01')
            ->containsStringInOutput('since 2099-01-01')
            ->assertExitCode(0);
    }

    /**
     * Four runs, one a day: the one of January the Nth took N.5 seconds.
     *
     * @test
     * @dataProvider chosenRuns
     *
     * @param float[] $values
     */
    public function since_and_last_choose_the_runs_of_the_series(string $options, array $values): void
    {
        foreach ([1, 2, 3, 4] as $day) {
            $this->seedRun("2026010$day-100000", "$day.50s");
        }

        $this->assertSame($values, $this->profileJson($options)['values']);
    }

    /**
     * @return array<string, array{string, float[]}>
     */
    public function chosenRuns(): array
    {
        return [
            'since the day of a run: that one counts' => ['--since=2026-01-03', [3.5, 4.5]],
            'since the day after it: it does not'     => ['--since=2026-01-04', [4.5]],
            'last, one fewer than there are'          => ['--last=3', [2.5, 3.5, 4.5]],
            'last, as many as there are'              => ['--last=4', [1.5, 2.5, 3.5, 4.5]],
            'last, one more than there are'           => ['--last=5', [1.5, 2.5, 3.5, 4.5]],
            'both, --last leaves fewer'               => ['--since=2026-01-02 --last=2', [3.5, 4.5]],
            'both, --since leaves fewer'              => ['--since=2026-01-04 --last=2', [4.5]],
        ];
    }

    /** @test */
    public function last_zero_is_rejected(): void
    {
        $this->artisan('profile qa --last=0')
            ->containsStringInOutput('positive integer')
            ->assertExitCode(1);
    }

    /** @test */
    public function invalid_metric_is_rejected(): void
    {
        $this->artisan('profile qa --metric=bogus')
            ->containsStringInOutput("Invalid --metric 'bogus'")
            ->assertExitCode(1);
    }

    /** @test */
    public function invalid_format_is_rejected(): void
    {
        $this->artisan('profile qa --format=xml')
            ->containsStringInOutput("Invalid --format 'xml'")
            ->assertExitCode(1);
    }

    /**
     * The whole payload. The values go in the order of the runs, here from
     * more to less, and not sorted as the percentiles need them.
     *
     * @test
     */
    public function json_format_emits_values_and_percentiles(): void
    {
        foreach (range(1, 21) as $day) {
            $this->seedRun(sprintf('202601%02d-100000', $day), (22 - $day) . '.50s');
        }

        $this->assertSame(
            [
                'flow'      => 'qa',
                'job'       => null,
                'metric'    => 'time',
                'unit'      => 's',
                'count'     => 21,
                'excluded'  => 0,
                'values'    => range(21.5, 1.5, 1),
                'min'       => 1.5,
                'p50'       => 11.5,
                'p95'       => 20.5,
                'max'       => 21.5,
                'trend'     => ['direction' => 'down', 'percent' => -62.5, 'window' => 10],
                'sparkline' => '██▇▇▇▆▆▆▅▅▅▄▄▃▃▃▂▂▂▁▁',
            ],
            $this->profileJson()
        );
    }
}
