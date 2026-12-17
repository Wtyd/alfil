<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\InterruptedRunTrait;

/**
 * 4.2 — the binary takes its jobs with it when a signal stops it. Up to 4.1 it
 * died on the spot: the jobs went on running, reparented, and a structured
 * format left an empty stdout.
 *
 * @group release
 */
class InterruptedRunReleaseTest extends ReleaseTestCase
{
    use InterruptedRunTrait;

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('needs ext-pcntl');
        }
        parent::setUp();
        $this->makeProject([
            'flows' => ['options' => ['processes' => 2], 'qa' => ['jobs' => ['a', 'b']]],
            'jobs'  => ['a' => $this->sleeper('a'), 'b' => $this->sleeper('b')],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
        parent::tearDown();
    }

    /** @test */
    public function phar_takes_its_jobs_with_it_when_a_signal_stops_it(): void
    {
        $process = $this->interrupt(
            [(string) realpath($this->alfil), 'flow', 'qa', '--format=json'],
            ['a', 'b'],
            [15]
        );

        $this->assertNoSleeperLeft('a', 'b');
        $this->assertSame(143, $process->getExitCode());
        $report = json_decode($process->getOutput(), true);
        $this->assertIsArray($report, $process->getOutput());
        $this->assertSame('interrupted by SIGTERM', $report['jobs'][0]['killedReason']);
    }
}
