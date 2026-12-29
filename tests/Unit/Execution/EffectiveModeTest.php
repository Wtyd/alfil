<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Symfony\Component\Console\Output\NullOutput;
use Tests\Doubles\FileUtilsFake;
use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\FlowRunner;
use Wtyd\Alfil\Execution\FlowRunRequest;
use Wtyd\Alfil\Execution\FlowsRunner;
use Wtyd\Alfil\Execution\FlowsRunRequest;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Hooks\HookRunner;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Output\ConditionsHeaderEmitter;
use Wtyd\Alfil\Output\ConfigWarningsEmitter;
use Wtyd\Alfil\Output\FlowResultRenderer;

/**
 * The mode a job really runs in, told by the files it gets, for every place that
 * can declare one and every command that starts the flow. The header of the run
 * shows what EffectiveOptionsResolver decided, which is not proof of it.
 *
 * The tables are in factors-effective-mode.md, with the rows that run in another
 * mode today: those have no case here.
 */
class EffectiveModeTest extends UnitTestCase
{
    /** What each mode leaves in a job over `src`: no two alike, so the files say which mode it ran in. */
    private const FILES = [
        'full'        => ['src'],
        'fast'        => ['src/Staged.php'],
        'fast-branch' => ['src/Branch.php', 'src/Staged.php'],
        'fast-dirty'  => ['src/Dirty.php'],
        '--files'     => ['src/Given.php'],
    ];

    private string $configFile;

    protected function setUp(): void
    {
        $this->configFile = sys_get_temp_dir() . '/alfil-mode-' . uniqid('', true) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->configFile);
    }

    /**
     * @test
     * @dataProvider declaredModes
     */
    public function a_job_runs_in_the_mode_of_the_first_level_that_declares_one(
        string $route,
        string $on,
        string $flow,
        string $job,
        string $expected
    ): void {
        $this->assertSame(self::FILES[$expected], $this->filesOfTheJob($route, $this->config($on, $flow, $job)));
    }

    public function declaredModes(): array
    {
        $table = [
            // on           flow    job           runs in        checked in
            ['-',           '-',    '-',          'full',        ['flow', 'flows', 'hook']],
            ['-',           '-',    'full',       'full',        ['flow', 'flows', 'hook']],
            ['-',           '-',    'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['-',           'full', '-',          'full',        ['flow', 'flows', 'hook']],
            ['-',           'full', 'full',       'full',        ['flow', 'flows', 'hook']],
            ['-',           'full', 'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['-',           'fast', '-',          'fast',        ['flow', 'hook']],
            ['-',           'fast', 'full',       'full',        ['flows', 'hook']],
            ['-',           'fast', 'fast-dirty', 'fast-dirty',  ['flows', 'hook']],
            ['no match',    '-',    '-',          'full',        ['flow', 'flows', 'hook']],
            ['no match',    '-',    'full',       'full',        ['flow', 'flows', 'hook']],
            ['no match',    '-',    'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['no match',    'full', '-',          'full',        ['flow', 'flows', 'hook']],
            ['no match',    'full', 'full',       'full',        ['flow', 'flows', 'hook']],
            ['no match',    'full', 'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['no match',    'fast', '-',          'fast',        ['flow', 'flows', 'hook']],
            ['no match',    'fast', 'full',       'full',        ['hook']],
            ['no match',    'fast', 'fast-dirty', 'fast-dirty',  ['hook']],
            ['full',        '-',    '-',          'full',        ['flow', 'flows', 'hook']],
            ['full',        '-',    'full',       'full',        ['flow', 'flows', 'hook']],
            ['full',        '-',    'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['full',        'full', '-',          'full',        ['flow', 'flows', 'hook']],
            ['full',        'full', 'full',       'full',        ['flow', 'flows', 'hook']],
            ['full',        'full', 'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['full',        'fast', '-',          'full',        ['flows']],
            ['full',        'fast', 'full',       'full',        ['flow', 'flows', 'hook']],
            ['full',        'fast', 'fast-dirty', 'fast-dirty',  ['flow', 'flows', 'hook']],
            ['fast-branch', '-',    '-',          'fast-branch', ['flow', 'flows']],
            ['fast-branch', '-',    'full',       'full',        ['hook']],
            ['fast-branch', '-',    'fast-dirty', 'fast-dirty',  ['hook']],
            ['fast-branch', 'full', '-',          'fast-branch', ['flow', 'flows']],
            ['fast-branch', 'full', 'full',       'full',        ['hook']],
            ['fast-branch', 'full', 'fast-dirty', 'fast-dirty',  ['hook']],
            ['fast-branch', 'fast', '-',          'fast-branch', ['flow', 'flows']],
            ['fast-branch', 'fast', 'full',       'full',        ['hook']],
            ['fast-branch', 'fast', 'fast-dirty', 'fast-dirty',  ['hook']],
        ];

        $cases = [];
        foreach ($table as [$on, $flow, $job, $expected, $routes]) {
            foreach ($routes as $route) {
                $cases["$route: on $on, flow $flow, job $job"] = [$route, $on, $flow, $job, $expected];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commandLineModes
     */
    public function the_command_line_wins_over_every_declared_mode(
        string $route,
        string $commandLine,
        string $on,
        string $flow,
        string $job
    ): void {
        $files = $this->filesOfTheJob($route, $this->config($on, $flow, $job), $commandLine);

        $this->assertSame(self::FILES[$commandLine], $files);
    }

    public function commandLineModes(): array
    {
        $cases = [];
        foreach (['flow', 'flows'] as $route) {
            $cases["$route: every level says full"] = [$route, 'fast', 'full', 'full', 'full'];
            $cases["$route: every level narrows otherwise"] = [$route, 'fast-branch', 'fast', 'fast', 'fast-dirty'];
            $cases["$route: no on, flow and job disagree"] = [$route, 'fast-dirty', '-', 'fast', 'full'];
            $cases["$route: --files"] = [$route, '--files', 'fast-branch', 'full', 'fast-dirty'];
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider hookReferences
     *
     * @param array<string, string> $reference
     */
    public function the_mode_of_the_hook_reference_wins_over_the_flow_but_not_over_the_job(
        array $reference,
        string $flow,
        string $job,
        string $expected
    ): void {
        $config = $this->config('-', $flow, $job)->setV3Hooks(['pre-commit' => [$reference]]);

        $this->assertSame(self::FILES[$expected], $this->filesOfTheJob('hook', $config));
    }

    public function hookReferences(): array
    {
        $toFlow = static fn (string $mode): array => ['flow' => 'qa', 'execution' => $mode];
        $toJob = static fn (string $mode): array => ['job' => 'lint', 'execution' => $mode];

        return [
            'to a flow: full, flow -, job -'              => [$toFlow('full'), '-', '-', 'full'],
            'to a flow: full, flow -, job full'           => [$toFlow('full'), '-', 'full', 'full'],
            'to a flow: full, flow full, job -'           => [$toFlow('full'), 'full', '-', 'full'],
            'to a flow: full, flow full, job full'        => [$toFlow('full'), 'full', 'full', 'full'],
            'to a flow: full, flow fast-branch, job -'    => [$toFlow('full'), 'fast-branch', '-', 'full'],
            'to a flow: full, flow fast-branch, job full' => [$toFlow('full'), 'fast-branch', 'full', 'full'],
            'to a flow: fast, flow -, job -'              => [$toFlow('fast'), '-', '-', 'fast'],
            'to a flow: fast, flow -, job fast'           => [$toFlow('fast'), '-', 'fast', 'fast'],
            'to a flow: fast, flow full, job -'           => [$toFlow('fast'), 'full', '-', 'fast'],
            'to a flow: fast, flow full, job fast'        => [$toFlow('fast'), 'full', 'fast', 'fast'],
            'to a flow: fast, flow fast-branch, job -'    => [$toFlow('fast'), 'fast-branch', '-', 'fast'],
            'to a flow: fast, flow fast-branch, job fast' => [$toFlow('fast'), 'fast-branch', 'fast', 'fast'],
            'to a job: -, job -'                          => [['job' => 'lint'], '-', '-', 'full'],
            'to a job: -, job full'                       => [['job' => 'lint'], '-', 'full', 'full'],
            'to a job: -, job fast'                       => [['job' => 'lint'], '-', 'fast', 'fast'],
            'to a job: full, job -'                       => [$toJob('full'), '-', '-', 'full'],
            'to a job: full, job full'                    => [$toJob('full'), '-', 'full', 'full'],
            'to a job: fast, job -'                       => [$toJob('fast'), '-', '-', 'fast'],
            'to a job: fast, job fast'                    => [$toJob('fast'), '-', 'fast', 'fast'],
        ];
    }

    /**
     * Each argument is the mode that level declares; '-' declares none. The rule of
     * `on` is for any branch, so the one CI exports does not matter.
     */
    private function config(string $on, string $flow, string $job): ConfigurationFileBuilder
    {
        $rules = $on === 'no match'
            ? ['no/such-branch' => ['execution' => 'fast-branch']]
            : ['*' => ['execution' => $on]];

        return (new ConfigurationFileBuilder(dirname($this->configFile)))
            ->setName(basename($this->configFile))
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3GlobalOptions(['main-branch' => 'master'])
            ->setV3Flows([
                'qa' => ['jobs' => ['lint']]
                    + ($on === '-' ? [] : ['on' => $rules])
                    + ($flow === '-' ? [] : ['execution' => $flow]),
            ])
            ->addV3Job('lint', 'phpstan', ['paths' => ['src']] + ($job === '-' ? [] : ['execution' => $job]));
    }

    /** @return string[] */
    private function filesOfTheJob(string $route, ConfigurationFileBuilder $config, ?string $commandLine = null): array
    {
        $config->buildInFileSystem();
        $given = null;
        if ($commandLine === '--files') {
            $given = new InputFilesResolution(InputFilesResolution::SOURCE_CLI, null, ['src/Given.php'], [], [], [], 1);
            $commandLine = null;
        }

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Staged.php']);
        $fileUtils->setBranchDiffFiles(['src/Branch.php']);
        $fileUtils->setWorktreeDiffFiles(['src/Dirty.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(
            ['src/Staged.php', 'src/Branch.php', 'src/Dirty.php', 'src/Given.php']
        );

        $plan = null;
        $executor = $this->createMock(FlowExecutor::class);
        $executor->method('execute')->willReturnCallback(static function (FlowPlan $executed) use (&$plan): FlowResult {
            $plan = $executed;
            return new FlowResult('qa', [], '0.00s');
        });
        $parser = new ConfigurationParser();
        $preparer = new FlowPreparer(new JobRegistry());
        $output = [
            $this->createMock(FlowResultRenderer::class),
            $this->createMock(ConditionsHeaderEmitter::class),
            $this->createMock(ConfigWarningsEmitter::class),
        ];
        $cli = [
            $this->configFile, null, null, [], [], $given, $commandLine,
            null, null, false, null, null, false, null, null, null, false, false,
        ];

        if ($route === 'flow') {
            $plan = (new FlowRunner($parser, $preparer, $fileUtils, $executor, ...$output))
                ->prepare(new FlowRunRequest('qa', ...$cli))->plan;
        } elseif ($route === 'flows') {
            $plan = (new FlowsRunner($parser, $preparer, $fileUtils, $executor, ...$output))
                ->prepare(new FlowsRunRequest(['qa'], ...$cli), new NullOutput())->plan;
        } else {
            (new HookRunner($preparer, $executor, $fileUtils, null, $parser))
                ->runEvent('pre-commit', $this->configFile, new NullOutput());
        }

        $this->assertNotNull($plan, 'The configuration of the row must be valid');

        return $plan->getJobs()[0]->getConfiguredPaths();
    }
}
