<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Jobs\PhpstanJob;
use Wtyd\Alfil\Jobs\PhpcsJob;
use Wtyd\Alfil\Jobs\PhpmdJob;
use Tests\Doubles\FileUtilsFake;

class FlowPreparerTest extends UnitTestCase
{
    private FlowPreparer $preparer;

    protected function setUp(): void
    {
        $this->preparer = new FlowPreparer(new JobRegistry());
    }

    /** @test */
    public function it_prepares_a_flow_into_job_instances()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
            'phpcs_src'   => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('lint', ['phpstan_src', 'phpcs_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(false, 2),
            $jobs,
            ['lint' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertEquals('lint', $plan->getFlowName());
        $this->assertCount(2, $plan->getJobs());
        $this->assertInstanceOf(PhpstanJob::class, $plan->getJobs()[0]);
        $this->assertInstanceOf(PhpcsJob::class, $plan->getJobs()[1]);
        $this->assertEquals(2, $plan->getOptions()->getProcesses());
    }

    /** @test */
    public function it_uses_flow_options_over_global()
    {
        $jobs = [
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
        ];

        $flowOptions = new OptionsConfiguration(true, 4);
        $flow = new FlowConfiguration('lint', ['phpcs_src'], $flowOptions);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(false, 1),
            $jobs,
            ['lint' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertTrue($plan->getOptions()->isFailFast());
        $this->assertEquals(4, $plan->getOptions()->getProcesses());
    }

    /** @test */
    public function it_prepares_a_single_job()
    {
        $jobConfig = new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]);
        $options = new OptionsConfiguration();

        $plan = $this->preparer->prepareSingleJob($jobConfig, $options);

        $this->assertEquals('phpstan_src', $plan->getFlowName());
        $this->assertCount(1, $plan->getJobs());
        $this->assertInstanceOf(PhpstanJob::class, $plan->getJobs()[0]);
    }

    /** @test */
    public function it_skips_missing_jobs_gracefully()
    {
        $jobs = [
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
        ];

        // Flow references a job that doesn't exist in config
        $flow = new FlowConfiguration('lint', ['phpcs_src', 'nonexistent']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['lint' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(1, $plan->getJobs());
    }

    /**
     * @test
     * Mata el mutante Continue_ → Break_ en línea 63: si un jobName no
     * existe en la config, real (`continue`) sigue procesando los siguientes
     * y mutado (`break`) corta el loop. Con el missing al principio del
     * flow, real produce 1 job y mutado produce 0.
     */
    public function missing_job_does_not_abort_subsequent_jobs()
    {
        $jobs = [
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('lint', ['nonexistent', 'phpcs_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['lint' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(1, $plan->getJobs());
        $this->assertInstanceOf(PhpcsJob::class, $plan->getJobs()[0]);
    }

    /**
     * @test
     * Mata el mutante ArrayItem en línea 77: el `=>` del literal de
     * `$skippedJobs` se cambia a `>`. Sin la clave `accelerable`, el array
     * tendría el elemento como índice 0 y no como clave nominal.
     */
    public function skipped_job_record_includes_accelerable_key()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        $skipped = $plan->getSkippedJobs();
        $this->assertArrayHasKey('phpstan_src', $skipped);
        $this->assertArrayHasKey('accelerable', $skipped['phpstan_src']);
        $this->assertTrue($skipped['phpstan_src']['accelerable']);
        $this->assertSame('phpstan', $skipped['phpstan_src']['type']);
        $this->assertSame(['src'], $skipped['phpstan_src']['paths']);
    }

    /**
     * @test
     * Mata el mutante Coalesce en línea 182: `$effectiveInvocation ??
     * ExecutionMode::FULL` se intercambia a `ExecutionMode::FULL ??
     * $effectiveInvocation`. La mutada siempre devuelve FULL ignorando el
     * modo invocado, así que un FAST explícito acaba reportado como FULL.
     */
    public function plan_preserves_explicit_invocation_mode()
    {
        $jobs = [
            'phpunit_tests' => new JobConfiguration('phpunit_tests', 'phpunit', [
                'configuration' => 'phpunit.xml',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpunit_tests']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config, null, [], [], ExecutionMode::FAST);

        $this->assertSame(ExecutionMode::FAST, $plan->getExecutionMode());
    }

    /** @test */
    public function it_excludes_jobs_by_name()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
            'phpcs_src'   => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
            'phpmd_src'   => new JobConfiguration('phpmd_src', 'phpmd', ['paths' => ['src'], 'rules' => 'codesize']),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src', 'phpmd_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config, null, ['phpcs_src', 'phpmd_src']);

        $this->assertCount(1, $plan->getJobs());
        $this->assertInstanceOf(PhpstanJob::class, $plan->getJobs()[0]);
    }

    /** @test */
    public function it_excludes_nothing_with_empty_exclude_list()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
            'phpcs_src'   => new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config, null, []);

        $this->assertCount(2, $plan->getJobs());
    }

    /** @test */
    public function it_ignores_exclude_names_that_dont_exist()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config, null, ['nonexistent']);

        $this->assertCount(1, $plan->getJobs());
    }

    /** @test */
    public function it_filters_paths_for_accelerable_jobs_in_fast_mode()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'tests/FooTest.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        $this->assertCount(1, $plan->getJobs());
        // The command should reference the filtered file, not the original directory
        $command = $plan->getJobs()[0]->buildCommand();
        $this->assertEquals('vendor/bin/phpstan analyse src/Foo.php', $command);
    }

    /** @test */
    public function it_skips_accelerable_jobs_when_no_staged_files_match()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']); // no files in src/

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        $this->assertCount(0, $plan->getJobs());
        $this->assertNotEmpty($validation->getWarnings());
        $this->assertStringContainsString('skipped', $validation->getWarnings()[0]);
    }

    /** @test */
    public function it_does_not_filter_non_accelerable_jobs_in_fast_mode()
    {
        $jobs = [
            'phpunit_tests' => new JobConfiguration('phpunit_tests', 'phpunit', [
                'configuration' => 'phpunit.xml',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpunit_tests']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        // phpunit is not accelerable, so it runs normally
        $this->assertCount(1, $plan->getJobs());
    }

    /** @test */
    public function it_filters_paths_in_prepare_single_job_fast_mode()
    {
        $jobConfig = new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]);

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'tests/FooTest.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepareSingleJob($jobConfig, new OptionsConfiguration(), $context);

        $this->assertCount(1, $plan->getJobs());
        $command = $plan->getJobs()[0]->buildCommand();
        $this->assertEquals('vendor/bin/phpstan analyse src/Foo.php', $command);
    }

    /** @test */
    public function it_only_passes_files_within_job_paths_not_other_directories()
    {
        $jobs = [
            'phpmd_src' => new JobConfiguration('phpmd_src', 'phpmd', [
                'paths' => ['src'],
                'rules' => 'unusedcode',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpmd_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([
            'src/Service.php',
            'database/migration.php',
            'config/app.php',
        ]);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Service.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        $this->assertCount(1, $plan->getJobs());
        $command = $plan->getJobs()[0]->buildCommand();
        // phpmd only receives src/Service.php, not database/ or config/ files
        $this->assertStringContainsString('src/Service.php', $command);
        $this->assertStringNotContainsString('database', $command);
        $this->assertStringNotContainsString('config', $command);
    }

    /** @test */
    public function it_respects_explicit_accelerable_false_override()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths' => ['src'],
                'accelerable' => false,
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']); // no match in src/

        $context = ExecutionContext::forFastMode($fileUtils);
        $plan = $this->preparer->prepare($flow, $config, $context);

        // accelerable=false overrides SUPPORTS_FAST=true, so phpstan runs with full paths
        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function invocation_mode_overrides_job_and_flow_execution()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'full', // job says full
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src'], null, ExecutionMode::FULL);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::create($fileUtils, 'master');

        // invocationMode='fast' should override the 'full' of both the job and the flow
        $plan = $this->preparer->prepare($flow, $config, $context, [], [], ExecutionMode::FAST);

        $this->assertCount(1, $plan->getJobs());
        $command = $plan->getJobs()[0]->buildCommand();
        $this->assertStringContainsString('src/Foo.php', $command);
    }

    /** @test */
    public function job_execution_overrides_flow_execution_when_no_invocation()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'full', // job says full
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src'], null, ExecutionMode::FAST);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']); // no files in src/

        $context = ExecutionContext::create($fileUtils, 'master');

        // No invocation mode. Job says full → runs with full paths even if no staged files match
        $plan = $this->preparer->prepare($flow, $config, $context);

        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function default_mode_is_full_when_nothing_configured()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        // No context, no invocation mode, no execution in config → full mode
        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function mixed_execution_modes_in_same_flow()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'fast',
            ]),
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', [
                'paths'     => ['src'],
                'execution' => 'full',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']); // no files in src/

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        // phpstan_src (fast): no staged files in src/ → skipped
        // phpcs_src (full): runs with full paths
        $this->assertCount(1, $plan->getJobs());
        $this->assertInstanceOf(PhpcsJob::class, $plan->getJobs()[0]);
    }

    /** @test */
    public function fast_branch_mode_uses_branch_diff_files()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'fast-branch',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([]); // nothing staged
        $fileUtils->setBranchDiffFiles(['src/OldChange.php']); // branch has changes
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/OldChange.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src/OldChange.php', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function fast_branch_fallback_to_full_when_diff_fails()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'fast-branch',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $fallbackValidation = new ValidationResult();
        $options = OptionsConfiguration::fromArray(['fast-branch-fallback' => 'full'], $fallbackValidation);

        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null); // diff failed

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        // Fallback to full → job runs with original paths
        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function fast_branch_fallback_to_fast_uses_staged_files()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'fast-branch',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $fallbackValidation = new ValidationResult();
        $options = OptionsConfiguration::fromArray(['fast-branch-fallback' => 'fast'], $fallbackValidation);

        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null); // diff failed
        $fileUtils->setModifiedfiles(['src/Staged.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Staged.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        // Fallback to fast → uses staged files
        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('src/Staged.php', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function fast_branch_fallback_to_fast_skips_job_when_no_staged_match()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'paths'     => ['src'],
                'execution' => 'fast-branch',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);
        $validation = new ValidationResult();

        $fallbackValidation = new ValidationResult();
        $options = OptionsConfiguration::fromArray(['fast-branch-fallback' => 'fast'], $fallbackValidation);

        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null); // diff failed
        $fileUtils->setModifiedfiles(['tests/FooTest.php']); // no files in src/

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        // Fallback to fast, but no staged files in src/ → skipped
        $this->assertCount(0, $plan->getJobs());
        $this->assertNotEmpty($validation->getWarnings());
    }

    /** @test */
    public function non_accelerable_job_runs_full_regardless_of_execution_mode()
    {
        $jobs = [
            'phpunit_tests' => new JobConfiguration('phpunit_tests', 'phpunit', [
                'configuration' => 'phpunit.xml',
                'execution'     => 'fast',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpunit_tests']);
        $validation = new ValidationResult();

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepare($flow, $config, $context);

        // phpunit is not accelerable, runs regardless of execution mode
        $this->assertCount(1, $plan->getJobs());
    }

    /**
     * @test
     * @dataProvider singleJobModePrecedenceCases
     *
     * Decision table of the mode resolution for a single job: the CLI
     * invocation wins over the job-declared `execution`, which in turn wins
     * over the FULL default. The two rows where both are declared *and
     * disagree* are the ones that pin the priority — with only one side
     * populated, swapping the two operands of the `??` is invisible.
     */
    public function single_job_plan_mode_puts_the_cli_invocation_over_the_declared_execution(
        ?string $invocationMode,
        ?string $declaredExecution,
        string $expectedMode
    ) {
        $config = ['paths' => ['src']];
        if ($declaredExecution !== null) {
            $config['execution'] = $declaredExecution;
        }
        $jobConfig = new JobConfiguration('phpstan_src', 'phpstan', $config);

        $plan = $this->preparer->prepareSingleJob(
            $jobConfig,
            new OptionsConfiguration(),
            $this->fastCapableContext(),
            $invocationMode
        );

        $this->assertSame($expectedMode, $plan->getExecutionMode());
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}>
     */
    public function singleJobModePrecedenceCases(): array
    {
        return [
            // invocation,            declared execution,     effective mode
            'neither declared'     => [null, null, ExecutionMode::FULL],
            'config fast only'     => [null, ExecutionMode::FAST, ExecutionMode::FAST],
            'config full only'     => [null, ExecutionMode::FULL, ExecutionMode::FULL],
            'cli fast only'        => [ExecutionMode::FAST, null, ExecutionMode::FAST],
            'cli fast beats full'  => [ExecutionMode::FAST, ExecutionMode::FULL, ExecutionMode::FAST],
            'cli full beats fast'  => [ExecutionMode::FULL, ExecutionMode::FAST, ExecutionMode::FULL],
        ];
    }

    /**
     * The same priority has to drive the *filtering*, not just the reported
     * mode: `--execution=full` on a job declaring `execution: fast` must hand
     * the tool its configured paths, and `--execution=fast` on a job
     * declaring `execution: full` must narrow them to the modified files.
     *
     * @test
     */
    public function single_job_file_filtering_follows_the_cli_invocation_not_the_declared_execution()
    {
        $declaredFast = new JobConfiguration('phpstan_src', 'phpstan', [
            'paths'     => ['src'],
            'execution' => ExecutionMode::FAST,
        ]);
        $declaredFull = new JobConfiguration('phpstan_src', 'phpstan', [
            'paths'     => ['src'],
            'execution' => ExecutionMode::FULL,
        ]);

        $overriddenToFull = $this->preparer->prepareSingleJob(
            $declaredFast,
            new OptionsConfiguration(),
            $this->fastCapableContext(),
            ExecutionMode::FULL
        );
        $overriddenToFast = $this->preparer->prepareSingleJob(
            $declaredFull,
            new OptionsConfiguration(),
            $this->fastCapableContext(),
            ExecutionMode::FAST
        );

        $this->assertStringNotContainsString(
            'src/Foo.php',
            $overriddenToFull->getJobs()[0]->buildCommand(),
            '--execution=full must keep the configured paths'
        );
        $this->assertStringContainsString(
            'src/Foo.php',
            $overriddenToFast->getJobs()[0]->buildCommand(),
            '--execution=fast must narrow to the modified files'
        );
    }

    private function fastCapableContext(): ExecutionContext
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        return ExecutionContext::create($fileUtils, 'master');
    }

    /** @test */
    public function single_job_respects_invocation_mode()
    {
        $jobConfig = new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]);

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $plan = $this->preparer->prepareSingleJob($jobConfig, new OptionsConfiguration(), $context, ExecutionMode::FAST);

        $this->assertCount(1, $plan->getJobs());
        $command = $plan->getJobs()[0]->buildCommand();
        $this->assertStringContainsString('src/Foo.php', $command);
    }

    /** @test */
    public function it_applies_global_executable_prefix_to_all_jobs()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', [
                'executable-path' => 'vendor/bin/phpcs',
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src']);

        $options = new OptionsConfiguration(false, 1, null, 'full', 'docker exec -i app');
        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(2, $plan->getJobs());
        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpcs', $plan->getJobs()[1]->buildCommand());
    }

    /** @test */
    public function it_applies_flow_executable_prefix_over_global()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
        ];

        $validation = new ValidationResult();
        $flowOptions = OptionsConfiguration::fromArray(['executable-prefix' => 'flow-prefix'], $validation);
        $flow = new FlowConfiguration('qa', ['phpstan_src'], $flowOptions);

        $globalOptions = OptionsConfiguration::fromArray(['executable-prefix' => 'global-prefix'], $validation);
        $config = new ConfigurationResult(
            'githooks.php',
            $globalOptions,
            $jobs,
            ['qa' => $flow],
            null,
            $validation
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertStringStartsWith('flow-prefix vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
    }

    /**
     * BUG-20 — global `executable-prefix` was lost when the flow declared its
     * own `options:` block to override an unrelated key (e.g. fail-fast or
     * processes). The block-level fallback `$flowOptions ?? $globalOptions`
     * in `EffectiveOptionsResolver::mergeOptionsBlock` only kept the prefix
     * when the flow did not declare options at all.
     *
     * @test
     */
    public function it_inherits_global_executable_prefix_when_flow_declares_partial_options()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
        ];

        // Flow declares options ONLY for fail-fast — must still inherit the
        // global executable-prefix.
        $flowOptions = new OptionsConfiguration(true, 1);
        $flow = new FlowConfiguration('qa', ['phpstan_src'], $flowOptions);

        $globalOptions = new OptionsConfiguration(false, 1, null, 'full', 'docker exec -i app');
        $config = new ConfigurationResult(
            'githooks.php',
            $globalOptions,
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
        // The unrelated override the flow asked for still applies:
        $this->assertTrue($plan->getOptions()->isFailFast());
    }

    /** @test */
    public function it_does_not_apply_prefix_when_option_is_empty()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertStringStartsWith('vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function it_respects_per_job_executable_prefix_override()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
            'lint_js' => new JobConfiguration('lint_js', 'custom', [
                'script' => 'npx eslint src/',
                'executable-prefix' => 'php7.4',
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'lint_js']);

        $options = new OptionsConfiguration(false, 1, null, 'full', 'docker exec -i app');
        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(2, $plan->getJobs());
        // phpstan uses global prefix
        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
        // lint_js uses per-job prefix
        $this->assertStringStartsWith('php7.4 npx eslint', $plan->getJobs()[1]->buildCommand());
    }

    /** @test */
    public function it_respects_per_job_executable_prefix_null_opt_out()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
                'executable-prefix' => null,
            ]),
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', [
                'executable-path' => 'vendor/bin/phpcs',
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src']);

        $options = new OptionsConfiguration(false, 1, null, 'full', 'docker exec -i app');
        $config = new ConfigurationResult(
            'githooks.php',
            $options,
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config);

        $this->assertCount(2, $plan->getJobs());
        // phpstan has explicit null → no prefix
        $this->assertStringStartsWith('vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
        // phpcs uses global prefix
        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpcs', $plan->getJobs()[1]->buildCommand());
    }

    /** @test */
    public function it_applies_executable_prefix_to_single_job()
    {
        $jobConfig = new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths' => ['src'],
        ]);

        $options = new OptionsConfiguration(false, 1, null, 'full', 'docker exec -i app');
        $plan = $this->preparer->prepareSingleJob($jobConfig, $options);

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function it_passes_cli_extra_args_to_all_jobs_in_flow()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
            'phpcs_src' => new JobConfiguration('phpcs_src', 'phpcs', [
                'executable-path' => 'vendor/bin/phpcs',
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src', 'phpcs_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $plan = $this->preparer->prepare($flow, $config, null, [], [], null, '--no-cache');

        $this->assertCount(2, $plan->getJobs());
        $this->assertStringContainsString('--no-cache', $plan->getJobs()[0]->buildCommand());
        $this->assertStringContainsString('--no-cache', $plan->getJobs()[1]->buildCommand());
    }

    /** @test */
    public function it_passes_cli_extra_args_to_single_job()
    {
        $jobConfig = new JobConfiguration('phpunit_all', 'phpunit', [
            'executable-path' => 'vendor/bin/phpunit',
        ]);

        $plan = $this->preparer->prepareSingleJob($jobConfig, new OptionsConfiguration(), null, null, '--filter=testFoo');

        $this->assertCount(1, $plan->getJobs());
        $this->assertStringContainsString('--filter=testFoo', $plan->getJobs()[0]->buildCommand());
    }

    /** @test */
    public function empty_cli_extra_args_do_not_alter_flow()
    {
        $jobs = [
            'phpstan_src' => new JobConfiguration('phpstan_src', 'phpstan', [
                'executable-path' => 'vendor/bin/phpstan',
                'paths' => ['src'],
            ]),
        ];

        $flow = new FlowConfiguration('qa', ['phpstan_src']);

        $config = new ConfigurationResult(
            'githooks.php',
            new OptionsConfiguration(),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        $planWithout = $this->preparer->prepare($flow, $config);
        $planWith = $this->preparer->prepare($flow, $config, null, [], [], null, '');

        $this->assertEquals(
            $planWithout->getJobs()[0]->buildCommand(),
            $planWith->getJobs()[0]->buildCommand()
        );
    }

    /**
     * Decision table over (mode × context-presence × effective-set × paths ×
     * accelerable × match-result). Adversarial coverage: each row is a distinct
     * equivalence class. Rows marked with ★ in the comment are the ones that
     * change behaviour with the BUG-15 fix (empty effective-set must skip
     * universally — accelerable or not, paths declared or not).
     *
     * @test
     * @dataProvider modeFilteringDecisionTable
     */
    public function it_filters_jobs_per_mode_decision_table(
        ?string $invocationMode,
        \Closure $jobFactory,
        \Closure $contextFactory,
        bool $expectSkip,
        ?string $expectSkipReason,
        ?array $expectFinalPaths,
        string $fastBranchFallback = 'full'
    ): void {
        /** @var JobConfiguration $jobConfig */
        $jobConfig = $jobFactory();
        /** @var ExecutionContext|null $context */
        $context = $contextFactory();

        $flow = new FlowConfiguration('qa', [$jobConfig->getName()]);
        $validation = new ValidationResult();
        $globalOptions = new OptionsConfiguration(false, 1, null, $fastBranchFallback);
        $config = new ConfigurationResult(
            'githooks.php',
            $globalOptions,
            [$jobConfig->getName() => $jobConfig],
            ['qa' => $flow],
            null,
            $validation
        );

        $plan = $this->preparer->prepare($flow, $config, $context, [], [], $invocationMode);

        if ($expectSkip) {
            $this->assertCount(0, $plan->getJobs(), 'job should be skipped');
            $skipped = $plan->getSkippedJobs();
            $this->assertArrayHasKey($jobConfig->getName(), $skipped);
            $this->assertSame($expectSkipReason, $skipped[$jobConfig->getName()]['reason']);
            $this->assertNotEmpty($validation->getWarnings());
            // Not necessarily the first: a fast-branch fallback says why before (BUG-53).
            $this->assertStringContainsString($expectSkipReason, implode("\n", $validation->getWarnings()));
            return;
        }

        $this->assertCount(1, $plan->getJobs(), 'job should be admitted');
        $this->assertSame($expectFinalPaths, $plan->getJobs()[0]->getConfiguredPaths());
    }

    /**
     * BUG-38: `githooks job` and git hooks that point at a job go through
     * prepareSingleJob(). The verdict (skip + reason, or run with these paths)
     * must not depend on the entry point, so the single-job path is checked
     * against the very same decision table as the flow path.
     *
     * @test
     * @dataProvider modeFilteringDecisionTable
     */
    public function single_job_follows_the_same_mode_decision_table(
        ?string $invocationMode,
        \Closure $jobFactory,
        \Closure $contextFactory,
        bool $expectSkip,
        ?string $expectSkipReason,
        ?array $expectFinalPaths,
        string $fastBranchFallback = 'full'
    ): void {
        /** @var JobConfiguration $jobConfig */
        $jobConfig = $jobFactory();
        /** @var ExecutionContext|null $context */
        $context = $contextFactory();
        $options = new OptionsConfiguration(false, 1, null, $fastBranchFallback);

        $plan = $this->preparer->prepareSingleJob($jobConfig, $options, $context, $invocationMode);

        if ($expectSkip) {
            $this->assertSame([], $plan->getJobs(), 'job should be skipped');
            $this->assertSame(['j'], array_keys($plan->getSkippedJobs()));
            $this->assertSame($expectSkipReason, $plan->getSkippedJobs()['j']['reason']);
            return;
        }

        $this->assertSame([], $plan->getSkippedJobs());
        $this->assertCount(1, $plan->getJobs(), 'job should be admitted');
        $this->assertSame($expectFinalPaths, $plan->getJobs()[0]->getConfiguredPaths());
    }

    /**
     * @return array<string, array{0: ?string, 1: \Closure, 2: \Closure, 3: bool, 4: ?string, 5: ?array<int,string>}>
     */
    public function modeFilteringDecisionTable(): array
    {
        $accelerableWithPaths    = static fn(): JobConfiguration => new JobConfiguration('j', 'phpstan', ['paths' => ['src']]);
        $accelerableNoPaths      = static fn(): JobConfiguration => new JobConfiguration('j', 'phpstan', []);
        $nonAccelerableWithPaths = static fn(): JobConfiguration => new JobConfiguration('j', 'phpunit', ['paths' => ['tests']]);
        $nonAccelerableNoPaths   = static fn(): JobConfiguration => new JobConfiguration('j', 'phpunit', []);

        $contextNull           = static fn(): ?ExecutionContext => null;
        // Match only src/Foo.php inside 'src' or 'tests'. The fake's
        // directoryContainsFile() ignores the directory and returns true for
        // anything in this list, so list ONLY the file we want admitted.
        $fastSrcMatch          = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setModifiedfiles(['src/Foo.php', 'docs/readme.md']);
            $f->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);
            return ExecutionContext::forFastMode($f);
        };
        $fastTestsMatch        = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setModifiedfiles(['tests/FooTest.php', 'docs/readme.md']);
            $f->setFilesThatShouldBeFoundInDirectories(['tests/FooTest.php']);
            return ExecutionContext::forFastMode($f);
        };
        $fastNoMatch           = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setModifiedfiles(['vendor/Foo.php']);
            return ExecutionContext::forFastMode($f);
        };
        $fastEmpty             = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setModifiedfiles([]);
            return ExecutionContext::forFastMode($f);
        };
        $fastBranchSrcMatch    = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles(['src/Foo.php']);
            $f->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastBranchTestsMatch  = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles(['tests/FooTest.php']);
            $f->setFilesThatShouldBeFoundInDirectories(['tests/FooTest.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastBranchNoMatch     = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles(['vendor/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastBranchEmpty       = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles([]);
            return ExecutionContext::create($f, 'master');
        };
        $fastBranchDiffFailedStagedEmpty = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles(null);
            $f->setModifiedfiles([]);
            return ExecutionContext::create($f, 'master');
        };
        $fastBranchDiffFailedNoStagedMatch = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setBranchDiffFiles(null);
            $f->setModifiedfiles(['vendor/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastDirtySrcMatch     = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setWorktreeDiffFiles(['src/Foo.php', 'docs/readme.md']);
            $f->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastDirtyNoMatch      = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setWorktreeDiffFiles(['vendor/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };
        $fastDirtyEmpty        = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setWorktreeDiffFiles([]);
            return ExecutionContext::create($f, 'master');
        };
        $fastDirtyNoRepo       = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setWorktreeDiffFiles(null);
            return ExecutionContext::create($f, 'master');
        };
        // The set of the three modes is empty: a merge in progress brings every file as it is.
        $allMergedAsIs         = static function (): ExecutionContext {
            $f = new FileUtilsFake();
            $f->setModifiedfiles([]);
            $f->setBranchDiffFiles([]);
            $f->setWorktreeDiffFiles([]);
            $f->setMergedFilesLeftOut(['src/Foo.php']);
            return ExecutionContext::create($f, 'master');
        };

        return [
            // Row 1 — FULL bypasses everything.
            '01 FULL + accel + paths + match' => [
                ExecutionMode::FULL, $accelerableWithPaths, $fastSrcMatch,
                false, null, ['src'],
            ],

            // Rows 2-3 — context null, modes get short-circuited.
            '02 FAST + accel + paths + null context' => [
                ExecutionMode::FAST, $accelerableWithPaths, $contextNull,
                false, null, ['src'],
            ],
            '03 FAST_BRANCH + accel + paths + null context' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $contextNull,
                false, null, ['src'],
            ],

            // Row 4 — FAST + accel + paths + empty set ⇒ skip (already worked pre-fix).
            '04 FAST + accel + paths + empty set' => [
                ExecutionMode::FAST, $accelerableWithPaths, $fastEmpty,
                true, 'no changes to validate', null,
            ],
            // ★ Row 5 — FAST + non-accel + paths + empty set ⇒ skip (NEW).
            '05 FAST + non-accel + paths + empty set ★' => [
                ExecutionMode::FAST, $nonAccelerableWithPaths, $fastEmpty,
                true, 'no changes to validate', null,
            ],
            // ★ Row 6 — FAST + accel + NO paths + empty set ⇒ skip (NEW).
            '06 FAST + accel + no paths + empty set ★' => [
                ExecutionMode::FAST, $accelerableNoPaths, $fastEmpty,
                true, 'no changes to validate', null,
            ],
            // ★ Row 7 — FAST + non-accel + NO paths + empty set ⇒ skip (NEW).
            '07 FAST + non-accel + no paths + empty set ★' => [
                ExecutionMode::FAST, $nonAccelerableNoPaths, $fastEmpty,
                true, 'no changes to validate', null,
            ],

            // Row 8 — FAST + accel + paths + matches ⇒ run with filtered paths.
            '08 FAST + accel + paths + match' => [
                ExecutionMode::FAST, $accelerableWithPaths, $fastSrcMatch,
                false, null, ['src/Foo.php'],
            ],
            // Row 9 — FAST + accel + paths + no match ⇒ skip (existing behaviour).
            '09 FAST + accel + paths + no match' => [
                ExecutionMode::FAST, $accelerableWithPaths, $fastNoMatch,
                true, 'no staged files match its paths', null,
            ],
            // Row 10 — FAST + non-accel + paths + match ⇒ run with ORIGINAL paths
            //          (NOT reduced to matched files — non-accel is binary admission).
            '10 FAST + non-accel + paths + match' => [
                ExecutionMode::FAST, $nonAccelerableWithPaths, $fastTestsMatch,
                false, null, ['tests'],
            ],
            // Row 11 — FAST + non-accel + NO paths + non-empty set ⇒ run.
            '11 FAST + non-accel + no paths + match' => [
                ExecutionMode::FAST, $nonAccelerableNoPaths, $fastSrcMatch,
                false, null, [],
            ],

            // Row 12 — FAST_BRANCH + accel + paths + empty set ⇒ skip (existing).
            '12 FAST_BRANCH + accel + paths + empty set' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchEmpty,
                true, 'no changes to validate', null,
            ],
            // ★ Row 13 — FAST_BRANCH + non-accel + paths + empty set ⇒ skip (NEW).
            '13 FAST_BRANCH + non-accel + paths + empty set ★' => [
                ExecutionMode::FAST_BRANCH, $nonAccelerableWithPaths, $fastBranchEmpty,
                true, 'no changes to validate', null,
            ],
            // ★ Row 14 — FAST_BRANCH + non-accel + NO paths + empty set ⇒ skip (NEW).
            '14 FAST_BRANCH + non-accel + no paths + empty set ★' => [
                ExecutionMode::FAST_BRANCH, $nonAccelerableNoPaths, $fastBranchEmpty,
                true, 'no changes to validate', null,
            ],

            // Row 15 — FAST_BRANCH + accel + paths + diff-failed + staged-empty
            //          + fallback=FAST: filterFiles returns null, fallback to FAST,
            //          empty → skip with fallback message (existing behaviour).
            '15 FAST_BRANCH (fallback=FAST) + diff-failed + staged empty' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchDiffFailedStagedEmpty,
                true, 'no staged files match its paths', null, 'fast',
            ],
            // Row 16 — FAST_BRANCH + accel + paths + diff-failed + no staged match
            //          + fallback=FAST ⇒ skip via fallback to FAST + no-match.
            '16 FAST_BRANCH (fallback=FAST) + diff-failed + no staged match' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchDiffFailedNoStagedMatch,
                true, 'no staged files match its paths', null, 'fast',
            ],
            // Row 17 — FAST_BRANCH + accel + paths + diff-failed + fallback=FULL
            //          (default): job runs with original paths (existing behaviour).
            '17 FAST_BRANCH (fallback=FULL) + diff-failed runs unfiltered' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchDiffFailedNoStagedMatch,
                false, null, ['src'],
            ],

            // Row 18 — FAST_BRANCH + accel + paths + matches ⇒ run with filtered paths.
            '18 FAST_BRANCH + accel + paths + match' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchSrcMatch,
                false, null, ['src/Foo.php'],
            ],
            // Row 19 — FAST_BRANCH + non-accel + paths + match ⇒ run with original paths.
            '19 FAST_BRANCH + non-accel + paths + match' => [
                ExecutionMode::FAST_BRANCH, $nonAccelerableWithPaths, $fastBranchTestsMatch,
                false, null, ['tests'],
            ],
            // Row 20 — FAST_BRANCH + accel + paths + no match ⇒ skip.
            '20 FAST_BRANCH + accel + paths + no match' => [
                ExecutionMode::FAST_BRANCH, $accelerableWithPaths, $fastBranchNoMatch,
                true, 'no staged files match its paths', null,
            ],

            // Rows 21-25 — FAST_DIRTY. Empty or unavailable worktree set skips
            // universally (no fallback to full); otherwise same rules as FAST.
            '21 FAST_DIRTY + accel + paths + empty set' => [
                ExecutionMode::FAST_DIRTY, $accelerableWithPaths, $fastDirtyEmpty,
                true, 'no changes to validate', null,
            ],
            '22 FAST_DIRTY + non-accel + paths + empty set' => [
                ExecutionMode::FAST_DIRTY, $nonAccelerableWithPaths, $fastDirtyEmpty,
                true, 'no changes to validate', null,
            ],
            '23 FAST_DIRTY + accel + paths + no repo (set unavailable)' => [
                ExecutionMode::FAST_DIRTY, $accelerableWithPaths, $fastDirtyNoRepo,
                true, 'no changes to validate', null,
            ],
            '24 FAST_DIRTY + accel + paths + match' => [
                ExecutionMode::FAST_DIRTY, $accelerableWithPaths, $fastDirtySrcMatch,
                false, null, ['src/Foo.php'],
            ],
            '25 FAST_DIRTY + accel + paths + no match' => [
                ExecutionMode::FAST_DIRTY, $accelerableWithPaths, $fastDirtyNoMatch,
                true, 'no staged files match its paths', null,
            ],

            // Rows 26-31 — a merge in progress that brings every file as it is.
            // There is no file to hand to a tool, but something did change: the
            // jobs that take none run, as with any other change.
            '26 FAST + accel + paths + all merged as it is' => [
                ExecutionMode::FAST, $accelerableWithPaths, $allMergedAsIs,
                true, 'no staged files match its paths', null,
            ],
            '27 FAST + non-accel + paths + all merged as it is ★' => [
                ExecutionMode::FAST, $nonAccelerableWithPaths, $allMergedAsIs,
                false, null, ['tests'],
            ],
            '28 FAST + non-accel + no paths + all merged as it is ★' => [
                ExecutionMode::FAST, $nonAccelerableNoPaths, $allMergedAsIs,
                false, null, [],
            ],
            '29 FAST_BRANCH + non-accel + no paths + all merged as it is ★' => [
                ExecutionMode::FAST_BRANCH, $nonAccelerableNoPaths, $allMergedAsIs,
                false, null, [],
            ],
            '30 FAST_DIRTY + non-accel + no paths + all merged as it is ★' => [
                ExecutionMode::FAST_DIRTY, $nonAccelerableNoPaths, $allMergedAsIs,
                false, null, [],
            ],
            '31 FAST_DIRTY + accel + paths + all merged as it is' => [
                ExecutionMode::FAST_DIRTY, $accelerableWithPaths, $allMergedAsIs,
                true, 'no staged files match its paths', null,
            ],
        ];
    }
}
