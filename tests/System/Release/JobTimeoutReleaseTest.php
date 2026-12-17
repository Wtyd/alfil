<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;
use Tests\Utils\Traits\InterruptedRunTrait;

/**
 * 4.2 — the binary kills a job that runs past its `timeout`. Up to 4.1 the key
 * was unknown and the job ran to its end.
 *
 * @group release
 */
class JobTimeoutReleaseTest extends ReleaseTestCase
{
    use InterruptedRunTrait;

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        parent::setUp();
        $this->makeProject([
            'flows' => ['options' => ['processes' => 2], 'qa' => ['jobs' => ['stuck', 'fine']]],
            'jobs'  => [
                'stuck' => ['timeout' => 1, 'script' => "sh -c 'sleep 8 & echo $! > stuck.pid; wait'", 'type' => 'custom'],
                'fine'  => ['type' => 'custom', 'script' => 'sleep 1.5'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
        parent::tearDown();
    }

    /** @test */
    public function phar_kills_only_the_job_that_runs_past_its_timeout(): void
    {
        $process = new Process([(string) realpath($this->alfil), 'flow', 'qa', '--format=json'], $this->project);
        $process->setTimeout(30);
        $process->run();

        $this->assertNoSleeperLeft('stuck');
        $jobs = array_column(json_decode($process->getOutput(), true)['jobs'], null, 'name');
        $this->assertFalse($jobs['stuck']['success']);
        $this->assertSame('timeout of 1s exceeded', $jobs['stuck']['killedReason']);
        $this->assertTrue($jobs['fine']['success']);
    }
}
