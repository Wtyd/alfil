<?php

declare(strict_types=1);

namespace Wtyd\Alfil\History;

use Wtyd\Alfil\Utils\Storage;

/**
 * Reads the persisted run history for a flow and extracts a single metric per
 * run (FEAT-5). Corrupt or unreadable payloads are skipped silently so a single
 * bad file never breaks `profile`.
 */
class RunHistoryReader
{
    public const METRIC_TIME = 'time';
    public const METRIC_PEAK_MEMORY = 'peak-memory';
    public const METRIC_PEAK_CORES = 'peak-cores';

    public const ALL_METRICS = [self::METRIC_TIME, self::METRIC_PEAK_MEMORY, self::METRIC_PEAK_CORES];

    /**
     * All runs persisted for `$flow`, oldest first, from `.alfil/history/` and
     * from `.githooks/history/`, where they were written until 4.0.
     *
     * @return RunRecord[]
     */
    public function listRuns(string $flow): array
    {
        $slug = RunHistoryStore::slug($flow);

        $records = [];
        foreach (RunHistoryStore::runsOf($slug) as $basename => $file) {
            $record = $this->decode($file, (string) $basename);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        usort($records, fn(RunRecord $left, RunRecord $right): int => strcmp($left->getSortKey(), $right->getSortKey()));

        return $records;
    }

    /**
     * The 95th percentile of the memory peak of each job, in MB, over every
     * run of every flow kept in the history: a job uses the same memory
     * whichever flow runs it. Only runs recorded with `--stats` carry the peak;
     * a job with none is left out. As in {@see RunHistoryStore::runsOf()}, the
     * same file name in both locations is one run, the one of `.alfil/history/`.
     *
     * @return array<string, int>
     */
    public function peakMemoryP95ByJob(): array
    {
        $peaks = [];
        $legacy = array_filter(
            glob(RunHistoryStore::LEGACY_HISTORY_DIR . '/*.json') ?: [],
            static fn (string $file): bool => !file_exists(RunHistoryStore::HISTORY_DIR . '/' . basename($file))
        );
        foreach (array_merge($legacy, glob(RunHistoryStore::HISTORY_DIR . '/*.json') ?: []) as $file) {
            foreach ($this->jobsOf($file) as $job) {
                if (is_string($job['name'] ?? null) && is_numeric($job['memoryPeak'] ?? null)) {
                    $peaks[$job['name']][] = (float) $job['memoryPeak'];
                }
            }
        }

        return array_map(static function (array $values): int {
            return (int) ceil(Percentiles::compute($values)['p95']);
        }, $peaks);
    }

    /**
     * The jobs of a run read straight from the file: a run executes without
     * the container that the Storage facade needs. One that cannot be read has
     * none; checking it first would not do, another Alfil may rotate it away
     * in between.
     *
     * @return array<array<string, mixed>>
     */
    private function jobsOf(string $file): array
    {
        try {
            $run = json_decode((string) file_get_contents($file), true);
        } catch (\Throwable $e) {
            return [];
        }
        $jobs = is_array($run) && is_array($run['jobs'] ?? null) ? $run['jobs'] : [];
        return array_filter($jobs, 'is_array');
    }

    /**
     * Numeric value of `$metric` for `$record`. When `$job` is given the metric
     * is read from that job's entry; otherwise it is the flow-level value.
     * Returns null when the metric is not available in the payload (e.g.
     * peak-memory/peak-cores on a run not recorded with --stats, or a job not
     * present in the run). peak-cores is flow-level only: a non-null `$job`
     * yields null.
     */
    public function extractMetric(RunRecord $record, string $metric, ?string $job): ?float
    {
        if ($job !== null && $job !== '') {
            return $this->extractJobMetric($record, $metric, $job);
        }
        return $this->extractFlowMetric($record, $metric);
    }

    private function extractFlowMetric(RunRecord $record, string $metric): ?float
    {
        $payload = $record->getPayload();

        if ($metric === self::METRIC_TIME) {
            return $this->parseSeconds($payload['totalTime'] ?? null);
        }
        if ($metric === self::METRIC_PEAK_MEMORY) {
            return $this->nestedNumber($payload, ['stats', 'memory', 'flowPeak', 'value']);
        }
        if ($metric === self::METRIC_PEAK_CORES) {
            return $this->nestedNumber($payload, ['stats', 'cores', 'flowPeak', 'value']);
        }
        return null;
    }

    private function extractJobMetric(RunRecord $record, string $metric, string $job): ?float
    {
        // peak-cores is a flow-level allocation peak; it has no per-job value.
        if ($metric === self::METRIC_PEAK_CORES) {
            return null;
        }

        $entry = $this->findJob($record, $job);
        if ($entry === null) {
            return null;
        }
        if ($metric === self::METRIC_TIME) {
            return isset($entry['duration']) && is_numeric($entry['duration']) ? (float) $entry['duration'] : null;
        }
        if ($metric === self::METRIC_PEAK_MEMORY) {
            return isset($entry['memoryPeak']) && is_numeric($entry['memoryPeak']) ? (float) $entry['memoryPeak'] : null;
        }
        return null;
    }

    /** Whether the run recorded a job with the given name. */
    public function hasJob(RunRecord $record, string $job): bool
    {
        return $this->findJob($record, $job) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findJob(RunRecord $record, string $job): ?array
    {
        $jobs = $record->getPayload()['jobs'] ?? [];
        if (!is_array($jobs)) {
            return null;
        }
        foreach ($jobs as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $job) {
                return $entry;
            }
        }
        return null;
    }

    private function decode(string $file, string $basename): ?RunRecord
    {
        try {
            $content = Storage::get($file);
        } catch (\Throwable $e) {
            return null;
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return new RunRecord($decoded, $basename);
    }

    /**
     * Parse a "1.23s" duration string into seconds.
     *
     * @param mixed $value
     */
    private function parseSeconds($value): ?float
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        return is_numeric(rtrim($value, 's')) ? (float) rtrim($value, 's') : null;
    }

    /**
     * @param array<string, mixed> $payload
     * @param string[] $path
     */
    private function nestedNumber(array $payload, array $path): ?float
    {
        $cursor = $payload;
        foreach ($path as $key) {
            if (!is_array($cursor) || !array_key_exists($key, $cursor)) {
                return null;
            }
            $cursor = $cursor[$key];
        }
        return is_numeric($cursor) ? (float) $cursor : null;
    }
}
