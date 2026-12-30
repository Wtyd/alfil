<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Doubles\FakeMemorySampler;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\Heartbeat;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * | Factor              | Classes                                            |
 * |---------------------|----------------------------------------------------|
 * | time since the last | below the interval · exactly it · several of them  |
 * | jobs running        | none · one · several                               |
 * | time of the job     | < 1 min · < 1 h · ≥ 1 h                            |
 * | memory              | unknown · MB · GB                                  |
 * | loop                | sequential · parallel                              |
 */
class HeartbeatTest extends UnitTestCase
{
    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stream = fopen('php://memory', 'w+');
    }

    /** @test */
    public function it_beats_once_per_interval(): void
    {
        $heartbeat = new Heartbeat($this->stream, 60, new FakeMemorySampler());
        $running = ['tests' => ['pid' => 10, 'start' => 1000.0]];

        $heartbeat->start(1000.0);
        $beats = [];
        foreach ([1059.9, 1060.0, 1061.0, 1119.0, 1120.0] as $now) {
            $heartbeat->tick($now, $running);
            $beats[] = count($this->lines());
        }

        $this->assertSame([0, 1, 1, 1, 2], $beats);
    }

    /** @test */
    public function it_says_nothing_when_no_job_is_running_and_beats_as_soon_as_one_is(): void
    {
        $heartbeat = new Heartbeat($this->stream, 60, new FakeMemorySampler());

        $heartbeat->start(1000.0);
        $heartbeat->tick(1070.0, []);
        $this->assertSame([], $this->lines());

        $heartbeat->tick(1071.0, ['tests' => ['pid' => 10, 'start' => 1070.0]]);
        $this->assertCount(1, $this->lines());
    }

    /**
     * @test
     * @dataProvider runningJobs
     */
    public function each_job_shows_its_time_and_the_memory_that_is_known(array $running, array $memory, string $line): void
    {
        $sampler = new FakeMemorySampler([$memory]);
        $heartbeat = new Heartbeat($this->stream, 60, $sampler);

        $heartbeat->start(0.0);
        $heartbeat->tick(10000.0, $running);

        $this->assertSame(["  \e[36mRUN\e[0m $line"], $this->lines());
        $this->assertSame([['a' => 10]], $sampler->calls);
    }

    /** @test `--no-ansi` and `NO_COLOR` reach the heartbeat too. */
    public function the_line_goes_without_color_when_it_is_off(): void
    {
        $heartbeat = new Heartbeat($this->stream, 60, new FakeMemorySampler([[]]), false);

        $heartbeat->start(0.0);
        $heartbeat->tick(61.0, ['a' => ['pid' => 10, 'start' => 0.0]]);

        $this->assertSame(['  RUN a (1m01s)'], $this->lines());
    }

    public function runningJobs(): array
    {
        $since = static function (float $seconds, ?int $pid = 10): array {
            return ['pid' => $pid, 'start' => 10000.0 - $seconds];
        };
        return [
            'seconds, memory unknown' => [['a' => $since(59.9)], [], 'a (59s)'],
            'one minute, MB'          => [['a' => $since(60)], ['a' => 1023], 'a (1m00s, 1023 MB)'],
            'minutes, GB'             => [['a' => $since(302)], ['a' => 1229], 'a (5m02s, 1.2 GB)'],
            'hours'                   => [['a' => $since(3900)], ['a' => 1024], 'a (1h05m, 1.0 GB)'],
            'one second short of an hour'  => [['a' => $since(3599)], [], 'a (59m59s)'],
            'exactly one hour'             => [['a' => $since(3600)], [], 'a (1h00m)'],
            'one second short of two hours' => [['a' => $since(7199)], [], 'a (1h59m)'],
            'a day, GB rounded down'       => [['a' => $since(86400)], ['a' => 51251], 'a (24h00m, 50.0 GB)'],
            'GB rounded up'                => [['a' => $since(60)], ['a' => 52378], 'a (1m00s, 51.2 GB)'],
            'several, one without pid' => [
                ['a' => $since(61), 'b' => $since(5, null)],
                ['a' => 300],
                'a (1m01s, 300 MB), b (5s)',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider loops
     */
    public function it_beats_while_the_jobs_of_a_run_are_in_flight(int $processes, array $expected): void
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $executor->setHeartbeat(new Heartbeat($this->stream, 0.02, new FakeMemorySampler()));
        $jobs = [];
        foreach (['one', 'two'] as $name) {
            $jobs[] = new CustomJob(new JobConfiguration($name, 'custom', ['script' => 'sleep 0.1']));
        }

        $executor->execute(new FlowPlan('qa', $jobs, new OptionsConfiguration(false, $processes)));

        $lines = $this->lines();
        $this->assertGreaterThanOrEqual(2, count($lines));
        foreach ($expected as $jobsInFlight) {
            $this->assertContains("  \e[36mRUN\e[0m $jobsInFlight", $lines);
        }
    }

    public function loops(): array
    {
        return [
            'sequential' => [1, ['one (0s)', 'two (0s)']],
            'parallel'   => [2, ['one (0s), two (0s)']],
        ];
    }

    /** @return string[] */
    private function lines(): array
    {
        return array_values(array_filter(explode("\n", (string) stream_get_contents($this->stream, -1, 0))));
    }
}
