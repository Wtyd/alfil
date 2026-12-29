<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\History\RunHistoryStore;
use Wtyd\Alfil\Utils\Storage;

/**
 * FEAT-5 · `profile:list` command — lists persisted runs for a flow.
 */
class ProfileListCommandTest extends SystemTestCase
{
    private function seedRun(string $timestamp, string $totalTime, int $passed, int $failed, int $skipped = 0): void
    {
        $payload = [
            'version'   => 2,
            'flow'      => 'qa',
            'totalTime' => $totalTime,
            'passed'    => $passed,
            'failed'    => $failed,
            'skipped'   => $skipped,
            'runtime'   => ['startedAt' => substr($timestamp, 0, 4) . '-01-01T10:00:00+00:00'],
            'jobs'      => [],
        ];
        Storage::put(RunHistoryStore::HISTORY_DIR . "/$timestamp-qa.json", strval(json_encode($payload)));
    }

    /** @test */
    public function it_reports_no_history_for_an_empty_flow(): void
    {
        $this->artisan('profile:list qa')
            ->containsStringInOutput("No run history for flow 'qa'.")
            ->assertExitCode(0);
    }

    /**
     * Oldest first. No two runs share a figure, so a swapped column shows.
     *
     * @test
     */
    public function it_lists_persisted_runs_in_a_table(): void
    {
        $this->seedRun('20260101-100000', '1.50s', 3, 0);
        $this->seedRun('20240101-100000', '2.50s', 2, 1);
        $this->seedRun('20250101-100000', '12.75s', 5, 4);
        $this->seedRun('20230101-100000', '0.05s', 10, 7);

        $this->artisan('profile:list qa')
            ->expectsTable(
                ['Timestamp', 'Total time', 'Passed', 'Failed'],
                [
                    ['2023-01-01T10:00:00+00:00', '0.05s', '10', '7'],
                    ['2024-01-01T10:00:00+00:00', '2.50s', '2', '1'],
                    ['2025-01-01T10:00:00+00:00', '12.75s', '5', '4'],
                    ['2026-01-01T10:00:00+00:00', '1.50s', '3', '0'],
                ]
            )
            ->assertExitCode(0);
    }

    /** @test The whole document: what the table shows, plus the skipped jobs and the file. */
    public function json_format_lists_runs(): void
    {
        $this->seedRun('20260101-100000', '1.50s', 3, 0, 2);
        $this->seedRun('20250101-100000', '2.50s', 4, 1);

        ob_start();
        $this->artisan('profile:list qa --format=json')->assertExitCode(0)->run();

        $this->assertSame(
            [
                'flow'  => 'qa',
                'count' => 2,
                'runs'  => [
                    [
                        'timestamp' => '2025-01-01T10:00:00+00:00', 'totalTime' => '2.50s',
                        'passed' => 4, 'failed' => 1, 'skipped' => 0, 'file' => '20250101-100000-qa.json',
                    ],
                    [
                        'timestamp' => '2026-01-01T10:00:00+00:00', 'totalTime' => '1.50s',
                        'passed' => 3, 'failed' => 0, 'skipped' => 2, 'file' => '20260101-100000-qa.json',
                    ],
                ],
            ],
            json_decode((string) ob_get_clean(), true)
        );
    }

    /** @test */
    public function json_format_of_an_empty_history_is_an_empty_list(): void
    {
        ob_start();
        $this->artisan('profile:list qa --format=json')->assertExitCode(0)->run();

        $this->assertSame(['flow' => 'qa', 'count' => 0, 'runs' => []], json_decode((string) ob_get_clean(), true));
    }

    /** @test */
    public function invalid_format_is_rejected(): void
    {
        $this->artisan('profile:list qa --format=xml')
            ->containsStringInOutput("Invalid --format 'xml'")
            ->assertExitCode(1);
    }
}
