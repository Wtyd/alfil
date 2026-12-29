<?php

declare(strict_types=1);

namespace Tests\System\History;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\History\RunHistoryReader;
use Wtyd\Alfil\History\RunHistoryStore;
use Wtyd\Alfil\Utils\Storage;

/**
 * FEAT-5 · reading and metric extraction over the persisted history. Fixtures
 * are hand-written JSON v2 payloads so the metric factor table (time /
 * peak-memory / peak-cores × flow / job, with and without --stats) is covered
 * directly.
 */
class RunHistoryReaderTest extends SystemTestCase
{
    private RunHistoryReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new RunHistoryReader();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function seedRun(string $timestamp, string $slug, array $payload, string $dir = RunHistoryStore::HISTORY_DIR): void
    {
        Storage::put("$dir/$timestamp-$slug.json", strval(json_encode($payload)));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function payloadRun(string $startedAt, string $totalTime, array $extra = []): array
    {
        return array_merge([
            'version'   => 2,
            'flow'      => 'qa',
            'totalTime' => $totalTime,
            'passed'    => 1,
            'failed'    => 0,
            'skipped'   => 0,
            'runtime'   => ['startedAt' => $startedAt],
            'jobs'      => [],
        ], $extra);
    }

    /** @test */
    public function it_lists_only_matching_flow_runs_oldest_first(): void
    {
        $this->seedRun('20260103-100000', 'qa', $this->payloadRun('2026-01-03T10:00:00+00:00', '3.00s'));
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s'));
        $this->seedRun('20260102-100000', 'tests', $this->payloadRun('2026-01-02T10:00:00+00:00', '9.00s')); // other flow

        $runs = $this->reader->listRuns('qa');

        $this->assertCount(2, $runs);
        $this->assertSame('2026-01-01T10:00:00+00:00', $runs[0]->getStartedAt());
        $this->assertSame('2026-01-03T10:00:00+00:00', $runs[1]->getStartedAt());
    }

    // ── 4.1: both locations are read (tests/Unit/History/factors.md) ──────

    /**
     * @test
     * @dataProvider locations
     *
     * A history written before 4.1 lives in .githooks/history and keeps being
     * read; runs of both locations come out as one series, oldest first.
     *
     * @param string[] $legacy `Y-m-d` of the runs in .githooks/history
     * @param string[] $current `Y-m-d` of the runs in .alfil/history
     * @param string[] $expected
     */
    public function it_reads_the_runs_of_both_locations_as_one_series(array $legacy, array $current, array $expected): void
    {
        foreach ([RunHistoryStore::LEGACY_HISTORY_DIR => $legacy, RunHistoryStore::HISTORY_DIR => $current] as $dir => $days) {
            foreach ($days as $day) {
                $this->seedRun(str_replace('-', '', $day) . '-100000', 'qa', $this->payloadRun("{$day}T10:00:00+00:00", '1.00s'), $dir);
            }
        }

        $days = array_map(static fn($run): string => substr((string) $run->getStartedAt(), 0, 10), $this->reader->listRuns('qa'));

        $this->assertSame($expected, $days);
    }

    /**
     * @return array<string, array{string[], string[], string[]}>
     */
    public function locations(): array
    {
        return [
            'neither'                      => [[], [], []],
            'the legacy location only'     => [['2026-01-02', '2026-01-01'], [], ['2026-01-01', '2026-01-02']],
            'the new location only'        => [[], ['2026-01-02', '2026-01-01'], ['2026-01-01', '2026-01-02']],
            'both, interleaved'            => [['2026-01-01', '2026-01-03'], ['2026-01-02', '2026-01-04'], ['2026-01-01', '2026-01-02', '2026-01-03', '2026-01-04']],
            'a legacy run newer than a new one' => [['2026-01-05'], ['2026-01-02'], ['2026-01-02', '2026-01-05']],
            'the same run in both: once'   => [['2026-01-01', '2026-01-02'], ['2026-01-02', '2026-01-03'], ['2026-01-01', '2026-01-02', '2026-01-03']],
        ];
    }

    /** @test The same file name in both locations is one run, and .alfil/ has the say. */
    public function the_new_location_wins_when_a_run_is_in_both(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '9.00s'), RunHistoryStore::LEGACY_HISTORY_DIR);
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s'));

        $runs = $this->reader->listRuns('qa');

        $this->assertCount(1, $runs);
        $this->assertSame(1.0, $this->reader->extractMetric($runs[0], RunHistoryReader::METRIC_TIME, null));
    }

    /** @test What Alfil keeps beside the runs — its .gitignore — is not a run. */
    public function it_ignores_what_is_not_a_run_in_either_location(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s'));
        Storage::put(RunHistoryStore::HISTORY_DIR . '/.gitignore', "*\n");
        Storage::put(RunHistoryStore::LEGACY_HISTORY_DIR . '/notes-qa.json', '{"flow":"qa"}');

        $this->assertCount(1, $this->reader->listRuns('qa'));
    }

    /** @test */
    public function it_skips_corrupt_payloads(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s'));
        Storage::put(RunHistoryStore::HISTORY_DIR . '/20260102-100000-qa.json', 'not json {{{');

        $this->assertCount(1, $this->reader->listRuns('qa'));
    }

    /** @test */
    public function it_extracts_flow_time_in_seconds(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '2.50s'));
        $run = $this->reader->listRuns('qa')[0];

        $this->assertSame(2.5, $this->reader->extractMetric($run, RunHistoryReader::METRIC_TIME, null));
    }

    /** @test */
    public function it_extracts_per_job_time_from_duration(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '5.00s', [
            'jobs' => [['name' => 'phpstan', 'duration' => 3.2, 'memoryPeak' => 120]],
        ]));
        $run = $this->reader->listRuns('qa')[0];

        $this->assertSame(3.2, $this->reader->extractMetric($run, RunHistoryReader::METRIC_TIME, 'phpstan'));
    }

    /** @test */
    public function peak_memory_is_null_without_stats_and_present_with_stats(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s')); // no stats
        $this->seedRun('20260102-100000', 'qa', $this->payloadRun('2026-01-02T10:00:00+00:00', '1.00s', [
            'stats' => ['cores' => ['flowPeak' => ['value' => 4]], 'memory' => ['flowPeak' => ['value' => 256]]],
        ]));

        $runs = $this->reader->listRuns('qa');

        $this->assertNull($this->reader->extractMetric($runs[0], RunHistoryReader::METRIC_PEAK_MEMORY, null));
        $this->assertSame(256.0, $this->reader->extractMetric($runs[1], RunHistoryReader::METRIC_PEAK_MEMORY, null));
        $this->assertSame(4.0, $this->reader->extractMetric($runs[1], RunHistoryReader::METRIC_PEAK_CORES, null));
    }

    /** @test */
    public function peak_cores_per_job_is_never_available(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s', [
            'stats' => ['cores' => ['flowPeak' => ['value' => 8]]],
        ]));
        $run = $this->reader->listRuns('qa')[0];

        $this->assertNull($this->reader->extractMetric($run, RunHistoryReader::METRIC_PEAK_CORES, 'phpstan'));
    }

    // ── What a job is expected to use (tests/Unit/History/factors.md) ──────

    /**
     * Read from the working directory and not through Storage, so for a moment
     * the working directory is the one that holds the history of the test.
     *
     * @return array<string, int>
     */
    private function peakMemoryP95ByJob(): array
    {
        $cwd = (string) getcwd();
        chdir(self::TESTS_PATH);
        try {
            return $this->reader->peakMemoryP95ByJob();
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @test
     * @dataProvider recordedPeaks
     *
     * @param array<array{string, string, array<int|float>}> $series location, flow and peak of the job in each run
     */
    public function the_memory_of_a_job_is_the_p95_of_its_peaks(array $series, int $expected): void
    {
        foreach ($series as $number => [$dir, $flow, $peaks]) {
            foreach ($peaks as $run => $peak) {
                $this->seedRun(sprintf('202601%02d-0000%02d', $number + 1, $run), $flow, [
                    'jobs' => [['name' => 'phpstan', 'memoryPeak' => $peak]],
                ], $dir);
            }
        }

        $this->assertSame(['phpstan' => $expected], $this->peakMemoryP95ByJob());
    }

    /**
     * @return array<string, array{array<array{string, string, array<int|float>}>, int}>
     */
    public function recordedPeaks(): array
    {
        $new = RunHistoryStore::HISTORY_DIR;
        $legacy = RunHistoryStore::LEGACY_HISTORY_DIR;
        $eighteen = array_fill(0, 18, 100);

        return [
            'one high peak in twenty: left out'       => [[[$new, 'qa', array_merge($eighteen, [100, 950])]], 100],
            'two high peaks in twenty: reserved for'  => [[[$new, 'qa', array_merge($eighteen, [950, 950])]], 950],
            'the runs of another flow count too'      => [[[$new, 'qa', $eighteen], [$new, 'tests', [950, 950]]], 950],
            'and those of the legacy location'        => [[[$new, 'qa', $eighteen], [$legacy, 'qa', [950, 950]]], 950],
            'a fraction of a megabyte: rounded up'    => [[[$new, 'qa', [100.2]]], 101],
        ];
    }

    /** @test The same file name in both locations is one run, and .alfil/ has the say, as in `profile`. */
    public function the_memory_of_a_run_in_both_locations_is_that_of_the_new_one(): void
    {
        foreach ([RunHistoryStore::HISTORY_DIR => 100, RunHistoryStore::LEGACY_HISTORY_DIR => 950] as $dir => $peak) {
            $this->seedRun('20260101-100000', 'qa', ['jobs' => [['name' => 'phpstan', 'memoryPeak' => $peak]]], $dir);
        }

        $this->assertSame(['phpstan' => 100], $this->peakMemoryP95ByJob());
    }

    /**
     * Beside a good run, whose two jobs keep their own peaks.
     *
     * @test
     * @dataProvider contentsWithoutAPeak
     */
    public function what_is_not_a_peak_teaches_nothing(string $content): void
    {
        $this->seedRun('20260101-100000', 'qa', [
            'jobs' => [['name' => 'phpstan', 'memoryPeak' => 120], ['name' => 'phpmd', 'memoryPeak' => 80]],
        ]);
        Storage::put(RunHistoryStore::HISTORY_DIR . '/20260102-100000-qa.json', $content);

        $this->assertSame(['phpstan' => 120, 'phpmd' => 80], $this->peakMemoryP95ByJob());
    }

    /**
     * @return array<string, array{string}>
     */
    public function contentsWithoutAPeak(): array
    {
        return [
            'a file cut short'             => ['{"jobs":[{"name":"phpstan","memoryPeak":999'],
            'a scalar'                     => ['999'],
            'jobs that are not a list'     => ['{"jobs":"phpstan"}'],
            'a job without a name'         => ['{"jobs":[{"memoryPeak":999}]}'],
            'a run without --stats'        => ['{"jobs":[{"name":"phpstan","memoryPeak":null},{"name":"phpcs"}]}'],
            'a peak that is not a number'  => ['{"jobs":[{"name":"phpstan","memoryPeak":"999 MB"}]}'],
        ];
    }

    /**
     * The runs are read to reserve memory before the jobs start: an entry that
     * cannot be read must not keep them from running.
     *
     * @test
     * @dataProvider entriesThatCannotBeRead
     */
    public function an_entry_that_cannot_be_read_teaches_nothing(string $dir, string $kind): void
    {
        $this->seedRun('20260101-100000', 'qa', ['jobs' => [['name' => 'phpstan', 'memoryPeak' => 120]]]);
        $entry = self::TESTS_PATH . "/$dir/20260102-100000-qa.json";
        @mkdir(dirname($entry), 0777, true);
        if ($kind === 'directory') {
            mkdir($entry);
        } elseif ($kind === 'fails when read') {
            if (!is_readable('/proc/self/mem')) {
                $this->markTestSkipped('It needs /proc (Linux)');
            }
            symlink('/proc/self/mem', $entry);
        } else {
            touch($entry);
            chmod($entry, 0);
        }

        try {
            $this->assertSame(['phpstan' => 120], $this->peakMemoryP95ByJob());
        } finally {
            // The cleanup of the suite follows the links.
            is_link($entry) && unlink($entry);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function entriesThatCannotBeRead(): array
    {
        return [
            'a directory'                              => [RunHistoryStore::HISTORY_DIR, 'directory'],
            'a directory, in the legacy location'      => [RunHistoryStore::LEGACY_HISTORY_DIR, 'directory'],
            'a file without permissions'               => [RunHistoryStore::HISTORY_DIR, 'file'],
            // As one that another Alfil rotates away between the check and the read.
            'a file that looks readable and is not'    => [RunHistoryStore::HISTORY_DIR, 'fails when read'],
            'a file without permissions, in the legacy location' => [RunHistoryStore::LEGACY_HISTORY_DIR, 'file'],
        ];
    }

    /** @test */
    public function unknown_job_yields_null_and_hasJob_is_false(): void
    {
        $this->seedRun('20260101-100000', 'qa', $this->payloadRun('2026-01-01T10:00:00+00:00', '1.00s', [
            'jobs' => [['name' => 'phpstan', 'duration' => 1.0]],
        ]));
        $run = $this->reader->listRuns('qa')[0];

        $this->assertNull($this->reader->extractMetric($run, RunHistoryReader::METRIC_TIME, 'ghost'));
        $this->assertFalse($this->reader->hasJob($run, 'ghost'));
        $this->assertTrue($this->reader->hasJob($run, 'phpstan'));
    }

    /** @test */
    public function listing_an_unknown_flow_returns_empty(): void
    {
        $this->assertSame([], $this->reader->listRuns('does-not-exist'));
    }
}
