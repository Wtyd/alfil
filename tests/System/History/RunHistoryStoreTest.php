<?php

declare(strict_types=1);

namespace Tests\System\History;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\History\RunHistoryStore;
use Wtyd\Alfil\Utils\Storage;

/**
 * FEAT-5 · persistence and FIFO rotation. The store only honours the `enabled`
 * flag handed by the runner; activation/dry-run logic lives in the runner and
 * is exercised by the persistence factor-table test.
 */
class RunHistoryStoreTest extends SystemTestCase
{
    private RunHistoryStore $store;

    private const STARTED_AT = '2026-06-10T14:30:05+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new RunHistoryStore();
    }

    private function result(string $flowName = 'qa'): FlowResult
    {
        return new FlowResult($flowName, [], '1.50s');
    }

    /**
     * @return string[] basenames present for a slug
     */
    private function files(string $slug, string $dir = RunHistoryStore::HISTORY_DIR): array
    {
        $names = [];
        foreach (Storage::files($dir) as $file) {
            if (RunHistoryStore::matchesFlow(basename($file), $slug)) {
                $names[] = basename($file);
            }
        }
        sort($names);
        return $names;
    }

    /**
     * @param string[] $days `Ymd` of the runs to seed, one a day at 10:00:00
     */
    private function seedRuns(string $dir, array $days, string $slug = 'qa'): void
    {
        foreach ($days as $day) {
            Storage::put("$dir/$day-100000-$slug.json", '{"flow":"' . $slug . '"}');
        }
    }

    /** @test */
    public function it_persists_the_payload_under_a_timestamped_filename(): void
    {
        $path = $this->store->persist($this->result(), self::STARTED_AT, true, 5);

        $this->assertNotNull($path);
        $this->assertSame(RunHistoryStore::HISTORY_DIR . '/20260610-143005-qa.json', $path);
        $decoded = json_decode(Storage::get($path), true);
        $this->assertSame('qa', $decoded['flow']);
        $this->assertSame(2, $decoded['version']);
    }

    /** @test A run saved as an error message is a run that `profile` does not have. */
    public function it_keeps_a_run_whose_tool_prints_bytes_that_are_not_utf8(): void
    {
        $result = new FlowResult('qa', [new JobResult('lint', false, "Espa\xf1a", '1s')], '1s');

        $path = $this->store->persist($result, self::STARTED_AT, true, 5);

        $this->assertSame(['lint'], array_column(json_decode(Storage::get($path), true)['jobs'] ?? [], 'name'));
    }

    /** @test */
    public function it_is_a_noop_when_disabled_or_size_not_positive(): void
    {
        $this->assertNull($this->store->persist($this->result(), self::STARTED_AT, false, 5));
        $this->assertNull($this->store->persist($this->result(), self::STARTED_AT, true, 0));
        $this->assertSame([], $this->files('qa'));
    }

    /** @test */
    public function same_second_runs_do_not_overwrite_each_other(): void
    {
        $this->store->persist($this->result(), self::STARTED_AT, true, 5);
        $this->store->persist($this->result(), self::STARTED_AT, true, 5);

        $this->assertCount(2, $this->files('qa'));
    }

    /** @test */
    public function rotation_keeps_only_the_newest_n_runs_per_flow(): void
    {
        // Seed four older runs, then persist one newer with size 3.
        foreach (['20260101-100000', '20260102-100000', '20260103-100000', '20260104-100000'] as $ts) {
            Storage::put(RunHistoryStore::HISTORY_DIR . "/$ts-qa.json", '{"flow":"qa"}');
        }

        $this->store->persist($this->result(), self::STARTED_AT, true, 3);

        $files = $this->files('qa');
        $this->assertCount(3, $files);
        $this->assertContains('20260610-143005-qa.json', $files); // newest kept
        $this->assertNotContains('20260101-100000-qa.json', $files); // oldest dropped
        $this->assertNotContains('20260102-100000-qa.json', $files);
    }

    /** @test */
    public function rotation_is_independent_per_flow_slug(): void
    {
        Storage::put(RunHistoryStore::HISTORY_DIR . '/20260101-100000-tests.json', '{"flow":"tests"}');

        $this->store->persist($this->result('qa'), self::STARTED_AT, true, 1);

        $this->assertCount(1, $this->files('qa'));
        $this->assertCount(1, $this->files('tests')); // untouched
    }

    /** @test */
    public function multiflow_name_is_sanitised_into_the_filename(): void
    {
        $path = $this->store->persist($this->result('a+b'), self::STARTED_AT, true, 5);

        $this->assertSame(RunHistoryStore::HISTORY_DIR . '/20260610-143005-a+b.json', $path);
    }

    // ── 4.1: .alfil/history, with .githooks/history still read (tests/Unit/History/factors.md) ──

    /** @test */
    public function it_writes_under_the_alfil_directory_and_never_under_the_legacy_one(): void
    {
        $this->seedRuns(RunHistoryStore::LEGACY_HISTORY_DIR, ['20260101']);

        $path = $this->store->persist($this->result(), self::STARTED_AT, true, 5);

        $this->assertSame('.alfil/history/20260610-143005-qa.json', $path);
        $this->assertSame(['20260101-100000-qa.json'], $this->files('qa', RunHistoryStore::LEGACY_HISTORY_DIR));
    }

    /**
     * @test
     * The history ignores itself: git lists nothing of a directory whose
     * every file is ignored, and the rest of .alfil/ stays committable.
     */
    public function it_keeps_a_gitignore_that_ignores_the_whole_history_directory(): void
    {
        $this->store->persist($this->result(), self::STARTED_AT, true, 5);
        $this->assertSame("*\n", Storage::get('.alfil/history/.gitignore'));

        Storage::put('.alfil/history/.gitignore', "*\n!keep-this\n");
        $this->store->persist($this->result(), '2026-06-11T14:30:05+00:00', true, 5);

        $this->assertSame("*\n!keep-this\n", Storage::get('.alfil/history/.gitignore'), 'an existing file is left as it is');
        $this->assertCount(2, $this->files('qa'), 'the .gitignore is not a run');
    }

    /**
     * @test
     * @dataProvider windowsOverBothLocations
     *
     * The window counts the runs of both locations and drops the oldest ones
     * wherever they are: by their timestamp, never by where they live.
     *
     * @param string[] $legacy days seeded in .githooks/history
     * @param string[] $current days seeded in .alfil/history
     * @param string[] $legacyLeft
     * @param string[] $currentLeft the run persisted on 20260610 included
     */
    public function the_window_counts_both_locations_and_drops_the_oldest(
        array $legacy,
        array $current,
        int $historySize,
        array $legacyLeft,
        array $currentLeft
    ): void {
        $this->seedRuns(RunHistoryStore::LEGACY_HISTORY_DIR, $legacy);
        $this->seedRuns(RunHistoryStore::HISTORY_DIR, $current);

        $this->store->persist($this->result(), self::STARTED_AT, true, $historySize);

        $name = static fn(string $day): string => $day === '20260610' ? '20260610-143005-qa.json' : "$day-100000-qa.json";
        $this->assertSame(
            [array_map($name, $legacyLeft), array_map($name, $currentLeft)],
            [$this->files('qa', RunHistoryStore::LEGACY_HISTORY_DIR), $this->files('qa')]
        );
    }

    /**
     * @return array<string, array{string[], string[], int, string[], string[]}>
     */
    public function windowsOverBothLocations(): array
    {
        return [
            'legacy only, one below the window'   => [['20260101'], [], 3, ['20260101'], ['20260610']],
            'legacy only, at the window'          => [['20260101', '20260102'], [], 3, ['20260101', '20260102'], ['20260610']],
            'legacy only, one above the window'   => [['20260101', '20260102', '20260103'], [], 3, ['20260102', '20260103'], ['20260610']],
            'both, one above: the oldest is legacy' => [['20260101'], ['20260102', '20260103'], 3, [], ['20260102', '20260103', '20260610']],
            'both, one above: the oldest is current' => [['20260102', '20260103'], ['20260101'], 3, ['20260102', '20260103'], ['20260610']],
            'both, far above the window'          => [['20260101', '20260103'], ['20260102', '20260104'], 2, [], ['20260104', '20260610']],
            'current only (as before 4.1)'        => [[], ['20260101', '20260102', '20260103'], 3, [], ['20260102', '20260103', '20260610']],
            'a window of one empties both'        => [['20260101'], ['20260102'], 1, [], ['20260610']],
        ];
    }

    /**
     * @test
     * The same run in both locations is one run: it takes one place in the
     * window, and when it falls out of it both copies go — a copy left behind
     * would come back as a run of its own.
     */
    public function a_run_present_in_both_locations_counts_once_and_leaves_both(): void
    {
        $this->seedRuns(RunHistoryStore::LEGACY_HISTORY_DIR, ['20260101', '20260102']);
        $this->seedRuns(RunHistoryStore::HISTORY_DIR, ['20260101', '20260102']);

        $this->store->persist($this->result(), self::STARTED_AT, true, 3);
        $this->assertSame(
            [['20260101-100000-qa.json', '20260102-100000-qa.json'], ['20260101-100000-qa.json', '20260102-100000-qa.json', '20260610-143005-qa.json']],
            [$this->files('qa', RunHistoryStore::LEGACY_HISTORY_DIR), $this->files('qa')],
            'two runs twice plus the new one are three runs: nothing is dropped'
        );

        $this->store->persist($this->result(), '2026-06-11T14:30:05+00:00', true, 3);
        $this->assertSame(
            [['20260102-100000-qa.json'], ['20260102-100000-qa.json', '20260610-143005-qa.json', '20260611-143005-qa.json']],
            [$this->files('qa', RunHistoryStore::LEGACY_HISTORY_DIR), $this->files('qa')]
        );
    }

    /** @test A run of the same second already in the legacy location is another run: it is not shadowed. */
    public function a_run_of_the_same_second_in_the_legacy_location_is_not_overwritten(): void
    {
        Storage::put(RunHistoryStore::LEGACY_HISTORY_DIR . '/20260610-143005-qa.json', '{"flow":"qa"}');

        $path = $this->store->persist($this->result(), self::STARTED_AT, true, 5);

        $this->assertSame('.alfil/history/20260610-143005-qa-1.json', $path);
    }

    /** @test */
    public function the_window_of_a_flow_leaves_the_other_flows_of_both_locations_alone(): void
    {
        $this->seedRuns(RunHistoryStore::LEGACY_HISTORY_DIR, ['20260101'], 'tests');
        $this->seedRuns(RunHistoryStore::HISTORY_DIR, ['20260102'], 'tests');
        $this->seedRuns(RunHistoryStore::LEGACY_HISTORY_DIR, ['20260103']);

        $this->store->persist($this->result('qa'), self::STARTED_AT, true, 1);

        $this->assertSame(
            [['20260101-100000-tests.json'], ['20260102-100000-tests.json'], [], ['20260610-143005-qa.json']],
            [
                $this->files('tests', RunHistoryStore::LEGACY_HISTORY_DIR),
                $this->files('tests'),
                $this->files('qa', RunHistoryStore::LEGACY_HISTORY_DIR),
                $this->files('qa'),
            ]
        );
    }
}
