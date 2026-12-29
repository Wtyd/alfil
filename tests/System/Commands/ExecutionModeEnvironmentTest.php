<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Utils\Traits\ExecutionModeEnvironmentTrait;

/**
 * The variables reach the process of the job in both execution loops and from
 * every command. Which values go with each mode is in ExecutionContextTest.
 *
 * @group git
 */
class ExecutionModeEnvironmentTest extends TestCase
{
    use ExecutionModeEnvironmentTrait;

    private string $alfil = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->alfil = getcwd() . '/alfil';
        $this->repositoryWithChanges();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider invocations
     */
    public function a_job_knows_the_mode_and_the_base(array $arguments, string $expected): void
    {
        // Left there by an outer Alfil: never a base of this run.
        $process = new Process(array_merge([PHP_BINARY, $this->alfil], $arguments), null, ['ALFIL_DIFF_BASE' => 'outer']);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(str_replace('BASE', $this->base, $expected), $this->seen());
    }

    public function invocations(): array
    {
        return [
            'flow'                         => [['flow', 'qa'], 'full none'],
            'flow --fast'                  => [['flow', 'qa', '--fast'], 'fast HEAD'],
            'flow --fast-dirty'            => [['flow', 'qa', '--fast-dirty'], 'fast-dirty HEAD'],
            'flow --fast-branch'           => [['flow', 'qa', '--fast-branch'], 'fast-branch BASE'],
            'flow --files'                 => [['flow', 'qa', '--files=staged.php'], 'files none'],
            'flow, mode of the flow'       => [['flow', 'orphan'], 'fast-branch BASE'],
            'flow in parallel'             => [['flow', 'both', '--fast-branch'], 'fast-branch BASE'],
            'flows'                        => [['flows', 'qa', 'both', '--fast'], 'fast HEAD'],
            'flows --files'                => [['flows', 'qa', '--files=staged.php'], 'files none'],
            'job'                          => [['job', 'env', '--fast-branch'], 'fast-branch BASE'],
            'job --files'                  => [['job', 'env', '--files=staged.php'], 'files none'],
            'hook:run pre-push'            => [['hook:run', 'pre-push'], 'fast-branch BASE'],
        ];
    }
}
