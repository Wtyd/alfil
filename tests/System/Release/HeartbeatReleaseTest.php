<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Symfony\Component\Process\Process;
use Tests\ReleaseTestCase;

/**
 * 4.2 — with `--show-progress` the binary says every minute what is running.
 * The interval is not configurable, so this one takes a minute.
 *
 * @group release
 */
class HeartbeatReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_says_what_is_running_after_a_minute_of_silence(): void
    {
        $config = getcwd() . '/' . self::TESTS_PATH . '/alfil.php';
        file_put_contents($config, $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('qa', ['long'])
            ->addV3Job('long', 'custom', ['script' => 'sleep 61'])
            ->buildPhp());

        $process = new Process([
            (string) realpath($this->alfil), 'flow', 'qa', '--format=json', '--show-progress', "--config=$config",
        ]);
        $process->setTimeout(90);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertTrue(json_decode($process->getOutput(), true)['success']);
        // The minute counts from the start of the run, which is a little before that of the job.
        $this->assertMatchesRegularExpression('/RUN\S* long \((59s|1m0\ds)(, \d+ MB)?\)/', $process->getErrorOutput());
    }
}
