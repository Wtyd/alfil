<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Doubles\FileUtilsFake;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowPreparer;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * In the fast modes a job only receives the files its tool reads.
 * Factor table: factors-file-extensions.md.
 */
class FlowPreparerFileExtensionsTest extends UnitTestCase
{
    private const MIXED = ['src/User.php', 'src/README.md', 'src/conf.json'];

    private function prepare(
        array $jobConfig,
        ExecutionContext $context,
        ?string $mode = null,
        array $options = []
    ): FlowPlan {
        $jobs = ['job' => new JobConfiguration('job', $jobConfig['type'], $jobConfig)];
        $flow = new FlowConfiguration('qa', ['job']);
        $config = new ConfigurationResult(
            'alfil.php',
            OptionsConfiguration::fromArray($options, new ValidationResult()),
            $jobs,
            ['qa' => $flow],
            null,
            new ValidationResult()
        );

        return (new FlowPreparer(new JobRegistry()))->prepare($flow, $config, $context, [], [], $mode);
    }

    private function staged(array $files): ExecutionContext
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles($files);
        $fileUtils->setFilesThatShouldBeFoundInDirectories($files);

        return ExecutionContext::forFastMode($fileUtils);
    }

    /** @return string[] */
    private function pathsOfTheJob(FlowPlan $plan): array
    {
        $this->assertCount(1, $plan->getJobs(), 'The job was skipped.');

        return $plan->getJobs()[0]->getConfiguredPaths();
    }

    public function stagedFilesProvider(): array
    {
        return [
            '#1 phpstan keeps only the .php' => ['phpstan', self::MIXED, ['src/User.php']],
            '#1 psalm keeps only the .php' => ['psalm', self::MIXED, ['src/User.php']],
            '#1 rector keeps only the .php' => ['rector', self::MIXED, ['src/User.php']],
            '#1 php-cs-fixer keeps only the .php' => ['php-cs-fixer', self::MIXED, ['src/User.php']],
            '#1 pint keeps only the .php' => ['pint', self::MIXED, ['src/User.php']],
            '#2 the extension is matched in any case' => ['phpstan', ['src/Old.PHP', 'src/a.md'], ['src/Old.PHP']],
            '#3 phtml, no extension and .php.dist are not read by phpstan' => [
                'phpstan',
                ['src/view.phtml', 'bin/console', 'src/config.php.dist', 'src/A.php'],
                ['src/A.php'],
            ],
            '#4 parallel-lint keeps its own extensions' => [
                'parallel-lint',
                ['src/A.php', 'src/view.phtml', 'src/t.phpt', 'src/README.md'],
                ['src/A.php', 'src/view.phtml', 'src/t.phpt'],
            ],
            '#5 phpcs sorts the files out itself' => ['phpcs', self::MIXED, self::MIXED],
            '#5 phpmd sorts the files out itself' => ['phpmd', self::MIXED, self::MIXED],
            '#13 phpcs leaves out the files PHPCS 4 sees without extension' => [
                'phpcs',
                ['src/pre-commit', 'src/.gitignore', 'src/.hidden.php', 'src/A.php', 'src/legacy.inc', 'src/app.js', 'src/README.md'],
                ['src/A.php', 'src/legacy.inc', 'src/app.js', 'src/README.md'],
            ],
            '#13 phpcbf leaves them out as well' => [
                'phpcbf',
                ['src/pre-commit', 'src/.env', 'src/A.php'],
                ['src/A.php'],
            ],
            '#13 a dot in a directory name does not count' => ['phpcs', ['src/v1.2/console', 'src/v1.2/A.php'], ['src/v1.2/A.php']],
            '#14 phpmd keeps them: phpmd 2.15 ignores them itself' => [
                'phpmd',
                ['src/pre-commit', 'src/.gitignore', 'src/A.php'],
                ['src/pre-commit', 'src/.gitignore', 'src/A.php'],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider stagedFilesProvider
     */
    public function a_job_receives_only_the_staged_files_its_tool_reads(string $type, array $staged, array $expected): void
    {
        $plan = $this->prepare(['type' => $type, 'paths' => ['src']], $this->staged($staged), ExecutionMode::FAST);

        $this->assertSame($expected, $this->pathsOfTheJob($plan));
    }

    /**
     * @test
     * #17 — Without a UTF-8 locale, as in many CI containers, PHP 7.4 reads the
     * name of `src/日本.php` as `.php`, and a dotfile does not reach phpcs.
     */
    public function a_name_that_starts_outside_ascii_is_not_a_dotfile(): void
    {
        $locale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C');
        try {
            $plan = $this->prepare(
                ['type' => 'phpcs', 'paths' => ['src']],
                $this->staged(['src/日本.php', 'src/日本', 'src/.日本.php', 'src/é.d/日本']),
                ExecutionMode::FAST
            );
        } finally {
            setlocale(LC_CTYPE, $locale);
        }

        $this->assertSame(['src/日本.php'], $this->pathsOfTheJob($plan));
    }

    /** @test */
    public function a_custom_job_marked_accelerable_receives_every_file(): void
    {
        $plan = $this->prepare(
            ['type' => 'custom', 'script' => 'tool {paths}', 'accelerable' => true, 'paths' => ['src']],
            $this->staged(self::MIXED),
            ExecutionMode::FAST
        );

        $this->assertSame(self::MIXED, $this->pathsOfTheJob($plan));
    }

    /** @test */
    public function a_job_whose_staged_files_it_does_not_read_is_skipped(): void
    {
        $plan = $this->prepare(['type' => 'phpstan', 'paths' => ['src']], $this->staged(['src/README.md']), ExecutionMode::FAST);

        $this->assertCount(0, $plan->getJobs());
        $this->assertSame('no staged files match its paths', $plan->getSkippedJobs()['job']['reason']);
    }

    /** @test */
    public function fast_branch_drops_the_files_the_tool_does_not_read(): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(self::MIXED);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(self::MIXED);

        $plan = $this->prepare(
            ['type' => 'phpstan', 'paths' => ['src']],
            ExecutionContext::create($fileUtils, 'master'),
            ExecutionMode::FAST_BRANCH
        );

        $this->assertSame(['src/User.php'], $this->pathsOfTheJob($plan));
    }

    /** @test #15 the reported case: a hook script under paths reached phpcs in fast-branch */
    public function fast_branch_leaves_a_file_without_extension_out_of_phpcs(): void
    {
        $changed = ['src/hooks/pre-commit', 'src/User.php'];
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles($changed);
        $fileUtils->setFilesThatShouldBeFoundInDirectories($changed);

        $plan = $this->prepare(
            ['type' => 'phpcs', 'paths' => ['src']],
            ExecutionContext::create($fileUtils, 'master'),
            ExecutionMode::FAST_BRANCH
        );

        $this->assertSame(['src/User.php'], $this->pathsOfTheJob($plan));
    }

    /** @test #16 only files without extension: the job is skipped, as when nothing is under its paths */
    public function phpcs_with_only_files_without_extension_is_skipped(): void
    {
        $plan = $this->prepare(['type' => 'phpcs', 'paths' => ['src']], $this->staged(['src/pre-commit']), ExecutionMode::FAST);

        $this->assertCount(0, $plan->getJobs());
        $this->assertSame('no staged files match its paths', $plan->getSkippedJobs()['job']['reason']);
    }

    public function fallbackProvider(): array
    {
        return [
            '#9 some files are left' => [self::MIXED, ['src/User.php']],
            '#8 nothing is left' => [['src/README.md'], null],
        ];
    }

    /**
     * @test
     * @dataProvider fallbackProvider
     */
    public function the_fallback_to_fast_drops_the_files_the_tool_does_not_read(array $staged, ?array $expected): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null);
        $fileUtils->setModifiedfiles($staged);
        $fileUtils->setFilesThatShouldBeFoundInDirectories($staged);

        $plan = $this->prepare(
            ['type' => 'phpstan', 'paths' => ['src']],
            ExecutionContext::create($fileUtils, 'master'),
            ExecutionMode::FAST_BRANCH,
            ['fast-branch-fallback' => 'fast']
        );

        if ($expected === null) {
            $this->assertCount(0, $plan->getJobs());
            $this->assertArrayHasKey('job', $plan->getSkippedJobs());
            return;
        }
        $this->assertSame($expected, $this->pathsOfTheJob($plan));
    }

    /** @test */
    public function a_failed_diff_with_fallback_to_full_keeps_the_configured_paths(): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null);

        $plan = $this->prepare(
            ['type' => 'phpstan', 'paths' => ['src']],
            ExecutionContext::create($fileUtils, 'master'),
            ExecutionMode::FAST_BRANCH,
            ['fast-branch-fallback' => 'full']
        );

        $this->assertSame(['src'], $this->pathsOfTheJob($plan));
    }

    /** @test */
    public function input_files_the_tool_does_not_read_skip_the_job(): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/README.md']);
        $resolution = new InputFilesResolution(InputFilesResolution::SOURCE_CLI, null, ['src/README.md'], [], [], [], 1);

        $plan = $this->prepare(
            ['type' => 'phpstan', 'paths' => ['src']],
            ExecutionContext::forInputFiles($resolution, $fileUtils),
            ExecutionMode::FAST
        );

        $this->assertCount(0, $plan->getJobs());
        $this->assertSame('no input files match its paths', $plan->getSkippedJobs()['job']['reason']);
    }

    /** @test */
    public function full_mode_keeps_the_configured_paths(): void
    {
        $plan = $this->prepare(['type' => 'phpstan', 'paths' => ['src']], $this->staged(['src/README.md']), ExecutionMode::FULL);

        $this->assertSame(['src'], $this->pathsOfTheJob($plan));
    }
}
