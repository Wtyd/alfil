<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — the memory axis without declaring `memory:` in each job. Up to 4.1
 * conf:check said nothing, system:info looked at the CPUs alone, and a flow
 * with only a `memory-budget` admitted jobs by cores.
 *
 * @group release
 */
class MemoryAwareAllocationReleaseTest extends ReleaseTestCase
{
    private string $project = '';

    private string $binary = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->binary = escapeshellarg((string) realpath($this->alfil));
        $this->project = sys_get_temp_dir() . '/alfil-memory-' . bin2hex(random_bytes(6));
        mkdir("$this->project/.alfil/history", 0777, true);
        // Each job used 800 MB the last time: two of them do not fit in 1000.
        file_put_contents("$this->project/.alfil/history/20261201-100000-qa.json", (string) json_encode([
            'flow' => 'qa',
            'jobs' => [['name' => 'a', 'memoryPeak' => 800], ['name' => 'b', 'memoryPeak' => 800]],
        ]));
        $job = ['type' => 'custom', 'script' => 'sleep 1'];
        file_put_contents("$this->project/alfil.php", "<?php\nreturn " . var_export([
            'flows' => [
                'options' => ['processes' => 2],
                'qa'      => ['jobs' => ['a', 'b'], 'options' => ['memory-budget' => ['warn-above' => 1000]]],
                'loose'   => ['jobs' => ['a', 'b']],
                'single'  => ['jobs' => ['a']],
                'chain'   => ['jobs' => ['a', ['job' => 'b', 'needs' => ['a']]]],
            ],
            'jobs'  => ['a' => $job, 'b' => $job],
        ], true) . ";\n");
    }

    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->project));
        parent::tearDown();
    }

    private function alfil(string $arguments, string $prefix = ''): array
    {
        $output = (string) shell_exec(
            "cd " . escapeshellarg($this->project) . " && $prefix $this->binary $arguments 2>/dev/null"
        );
        return (array) json_decode($output, true);
    }

    /**
     * With one CPU, a job waits for its turn while it is still a copy of Alfil, with the memory of Alfil.
     * It is a matter of luck which ones are measured then: with 30 jobs there is always some.
     *
     * @test
     */
    public function phar_does_not_count_its_own_memory_as_that_of_a_job(): void
    {
        if (trim((string) shell_exec('command -v taskset')) === '') {
            $this->markTestSkipped('It needs taskset (Linux) to run on one CPU');
        }
        preg_match('/^Cpus_allowed_list:\s+(\d+)/m', (string) file_get_contents('/proc/self/status'), $cpu);
        $names = array_map(static fn (int $number): string => "nap_$number", range(1, 30));
        $jobs = array_fill_keys($names, ['type' => 'custom', 'script' => 'exec sleep 0.05']);
        file_put_contents("$this->project/naps.php", "<?php\nreturn " . var_export([
            'flows' => ['options' => ['processes' => 6], 'qa' => ['jobs' => $names]],
            'jobs'  => $jobs,
        ], true) . ";\n");

        $payload = $this->alfil('flow qa --config=naps.php --stats --format=json', "taskset -c $cpu[1]");

        $peaks = array_column($payload['jobs'], 'memoryPeak', 'name');
        $this->assertCount(30, $peaks);
        // A `sleep` uses 3 MB; Alfil, more than 20.
        $this->assertLessThan(10, max($peaks));
    }

    /** @test */
    public function phar_warns_about_a_parallel_flow_without_memory_budget(): void
    {
        $payload = $this->alfil('conf:check --format=json');

        $this->assertContains(
            "Flows 'loose' run jobs in parallel with no 'memory-budget': they admit jobs by cores alone, and together"
            . ' the jobs can use more memory than the machine has.',
            $payload['warnings']
        );
    }

    /** @test */
    public function phar_reports_the_memory_in_system_info(): void
    {
        $payload = $this->alfil('system:info --format=json');

        $this->assertSame(2, $payload['version']);
        $this->assertSame(800, $payload['memory']['largestJobMb']);
    }

    /** @test */
    public function phar_runs_with_a_directory_among_the_runs_of_the_history(): void
    {
        mkdir("$this->project/.alfil/history/copy.json");

        $this->assertTrue($this->alfil('flow qa --only-jobs=a --format=json')['success'] ?? null);
        $this->assertSame(800, $this->alfil('system:info --format=json')['memory']['largestJobMb'] ?? null);
    }

    /** @test */
    public function phar_counts_once_a_run_that_is_in_both_locations_of_the_history(): void
    {
        mkdir("$this->project/.githooks/history", 0777, true);
        file_put_contents("$this->project/.githooks/history/20261201-100000-qa.json", (string) json_encode([
            'flow' => 'qa',
            'jobs' => [['name' => 'a', 'memoryPeak' => 950]],
        ]));

        $this->assertSame(800, $this->alfil('system:info --format=json')['memory']['largestJobMb'] ?? null);
    }

    /** @test */
    public function phar_keeps_apart_the_jobs_whose_history_does_not_fit_together(): void
    {
        $payload = $this->alfil('flow qa --format=json');

        // One second each: together they would take one.
        $this->assertTrue($payload['success']);
        $this->assertGreaterThanOrEqual(1.9, (float) rtrim($payload['totalTime'], 's'));
    }
}
