<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Utils\ConfigurationFileBuilder;

/**
 * The commands that run jobs say once, on stderr, that Xdebug slows them down.
 * Runs Alfil in a subprocess with the PHP of the suite: without Xdebug in it
 * (CI) the cases that need it are skipped.
 *
 * Factor table: tests/Unit/Utils/factors-xdebug.md.
 */
class XdebugWarningTest extends TestCase
{
    private const WARNING = 'Xdebug is on (mode: debug)';

    private string $project = '';

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/alfil-xdebug-' . bin2hex(random_bytes(6));
        mkdir($this->project);
        (new ConfigurationFileBuilder($this->project))
            ->setName('alfil.php')
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->addV3Flow('qa', ['fine'])
            ->addV3Job('fine', 'custom', ['script' => 'true'])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->project));
    }

    private function alfil(array $arguments, string $xdebugMode): Process
    {
        $process = new Process(
            array_merge([PHP_BINARY, getcwd() . '/alfil'], $arguments),
            $this->project,
            ['XDEBUG_MODE' => $xdebugMode]
        );
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    private function requireXdebug(): void
    {
        if (!extension_loaded('xdebug')) {
            $this->markTestSkipped('This PHP has no Xdebug.');
        }
    }

    public function commands(): array
    {
        return [
            'flow'     => [['flow', 'qa']],
            'flows'    => [['flows', 'qa']],
            'job'      => [['job', 'fine']],
            'hook:run' => [['hook:run', 'pre-commit']],
        ];
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function it_warns_once_when_xdebug_is_on(array $arguments): void
    {
        $this->requireXdebug();

        $process = $this->alfil($arguments, 'debug');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(1, substr_count($process->getErrorOutput(), self::WARNING));
        $this->assertStringNotContainsString('Xdebug', $process->getOutput());
    }

    /**
     * @test
     * @dataProvider commands
     */
    public function it_says_nothing_when_xdebug_is_off(array $arguments): void
    {
        $process = $this->alfil($arguments, 'off');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringNotContainsString('Xdebug', $process->getErrorOutput() . $process->getOutput());
    }

    /** @test */
    public function the_json_on_stdout_stays_clean(): void
    {
        $this->requireXdebug();

        $process = $this->alfil(['flow', 'qa', '--format=json'], 'debug');

        $this->assertStringContainsString(self::WARNING, $process->getErrorOutput());
        $this->assertIsArray(json_decode($process->getOutput(), true), $process->getOutput());
    }

    /** @test */
    public function the_agent_gets_no_warning_as_feedback(): void
    {
        $this->requireXdebug();

        $process = $this->alfil(['flow', 'qa', '--format=agent-hook'], 'debug');

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringNotContainsString('Xdebug', $process->getErrorOutput() . $process->getOutput());
    }
}
