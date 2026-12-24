<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\ProcessTreeFixtureTrait;

/**
 * Release guard for the process-tree kill (BUG-35, 3.8): the compiled .phar
 * must terminate the whole tree of a job when `memory-budget.fail-above`
 * fires. Same 3-level fixture as the system test (wrapper → inner shell →
 * sleeper + memory burner), asserted by PID against the OS, so a binary
 * shipped without the fix fails here with "survived the kill".
 *
 * @group release
 */
class ProcessTreeKillReleaseTest extends ReleaseTestCase
{
    use ProcessTreeFixtureTrait;

    private string $base;

    private string $shellPidFile;

    private string $sleeperPidFile;

    private string $burnerPidFile;

    protected function setUp(): void
    {
        $this->skipUnlessTreeKillSupported();
        parent::setUp();

        $this->base = getcwd() . '/' . self::TESTS_PATH;
        $this->shellPidFile = $this->base . '/inner-shell.pid';
        $this->sleeperPidFile = $this->base . '/sleeper.pid';
        $this->burnerPidFile = $this->base . '/burner.pid';
    }

    protected function tearDown(): void
    {
        foreach ([$this->burnerPidFile, $this->sleeperPidFile, $this->shellPidFile] as $pidFile) {
            if (is_file($pidFile)) {
                $this->killIfAlive((int) trim((string) file_get_contents($pidFile)));
            }
        }
        parent::tearDown();
    }

    /** @test */
    public function phar_kills_the_whole_process_tree_when_memory_budget_fail_above_fires(): void
    {
        [$exitCode, $stdout] = $this->runFlowOverTheBudget('json');
        $decoded = json_decode($stdout, true);

        $this->assertSame(1, $exitCode, 'the flow must fail once the budget is crossed');
        $this->assertIsArray($decoded, 'stdout is not JSON: ' . $stdout);
        $this->assertSame('flow memory-budget exceeded', $decoded['jobs'][0]['killedReason'] ?? null);
        $this->assertProcessGone($this->readPidFile($this->shellPidFile), 'inner shell');
        $this->assertProcessGone($this->readPidFile($this->sleeperPidFile), 'sleeper (grandchild of the wrapper)');
        $this->assertProcessGone($this->readPidFile($this->burnerPidFile), 'memory burner (the process holding the RAM)');
    }

    public function whereTheKillIsToldProvider(): array
    {
        return [
            'text, where the output of the job is shown' => ['text', 'Job killed: flow memory-budget exceeded'],
            'junit, in the message of the failure'       => ['junit', 'message="tree killed: flow memory-budget exceeded"'],
        ];
    }

    /**
     * 4.2 — up to 4.1 only `killedReason` and the agent hook said why the job
     * had died: the text showed what the job had written and nothing else, and
     * the JUnit failure said `tree failed`.
     *
     * @test
     * @dataProvider whereTheKillIsToldProvider
     */
    public function phar_says_that_the_memory_budget_killed_the_job(string $format, string $expected): void
    {
        [$exitCode, $stdout] = $this->runFlowOverTheBudget($format);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($expected, $stdout);
    }

    /** @return array{0: int, 1: string} exit code and stdout */
    private function runFlowOverTheBudget(string $format): array
    {
        $burner = getcwd() . '/tests/Fixtures/scripts/memory-burner.php';
        $config = [
            'flows' => [
                'options' => ['memory-budget' => ['warn-above' => 16, 'fail-above' => 32]],
                'qa' => ['jobs' => ['tree']],
            ],
            'jobs' => [
                'tree' => [
                    'type'   => 'custom',
                    'script' => $this->sleeperTreeScript($this->shellPidFile, $this->sleeperPidFile, $this->burnerPidFile, $burner, 64),
                ],
            ],
        ];
        file_put_contents($this->base . '/githooks.php', "<?php\nreturn " . var_export($config, true) . ";\n");

        $output = [];
        exec(
            sprintf('cd %s && ./alfil flow qa --format=%s --config=githooks.php 2>/dev/null', self::TESTS_PATH, $format),
            $output,
            $exitCode
        );

        return [$exitCode, implode("\n", $output)];
    }
}
