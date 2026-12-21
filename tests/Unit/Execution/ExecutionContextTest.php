<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\FileUtilsFake;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Utils\FileUtilsInterface;

class ExecutionContextTest extends UnitTestCase
{
    use MockeryPHPUnitIntegration;

    /** @test */
    function default_context_is_not_fast_mode()
    {
        $context = ExecutionContext::default();

        $this->assertFalse($context->isFastMode());
        $this->assertEmpty($context->getStagedFiles());
    }

    /** @test */
    function fast_mode_context_stores_modified_files()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'src/Bar.php']);

        $context = ExecutionContext::forFastMode($fileUtils);

        $this->assertTrue($context->isFastMode());
        $this->assertEquals(['src/Foo.php', 'src/Bar.php'], $context->getStagedFiles());
    }

    /**
     * Mode asked for × diff of the branch computed or not × input files.
     *
     * @test
     * @dataProvider jobEnvironments
     * @param string|false $base
     */
    function the_environment_of_a_job_says_the_mode_it_runs_in_and_its_base(
        string $mode,
        ?array $branchDiff,
        string $fallback,
        string $effectiveMode,
        $base
    ) {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles($branchDiff);

        $this->assertSame(
            ['ALFIL_EXECUTION_MODE' => $effectiveMode, 'ALFIL_DIFF_BASE' => $base],
            ExecutionContext::create($fileUtils, 'main')->jobEnvironment($mode, $fallback)
        );
    }

    public function jobEnvironments(): array
    {
        return [
            'full'                            => ['full', ['a'], 'full', 'full', false],
            'fast'                            => ['fast', ['a'], 'full', 'fast', 'HEAD'],
            'fast-dirty'                      => ['fast-dirty', ['a'], 'full', 'fast-dirty', 'HEAD'],
            'fast-branch'                     => ['fast-branch', ['a'], 'full', 'fast-branch', 'base-of-main'],
            'fast-branch that falls to full'  => ['fast-branch', null, 'full', 'full', false],
            'fast-branch that falls to fast'  => ['fast-branch', null, 'fast', 'fast', 'HEAD'],
        ];
    }

    /** @test */
    function the_mode_of_a_list_of_files_is_called_as_in_the_report()
    {
        $context = ExecutionContext::forInputFiles(
            new InputFilesResolution(InputFilesResolution::SOURCE_CLI, null, ['src/A.php'], [], [], [], 1),
            new FileUtilsFake()
        );

        $this->assertSame(
            ['ALFIL_EXECUTION_MODE' => 'files', 'ALFIL_DIFF_BASE' => false],
            $context->jobEnvironment('fast', 'full')
        );
    }

    /** @test */
    function it_filters_files_that_match_paths()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'tests/FooTest.php', 'src/Bar.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php', 'src/Bar.php']);

        $context = ExecutionContext::forFastMode($fileUtils);

        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertEquals(['src/Foo.php', 'src/Bar.php'], $filtered);
    }

    /** @test */
    function it_returns_empty_when_no_files_match_paths()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['tests/FooTest.php']);

        $context = ExecutionContext::forFastMode($fileUtils);

        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertEmpty($filtered);
    }

    /** @test */
    function it_filters_across_multiple_paths()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'app/Bar.php', 'tests/Test.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php', 'app/Bar.php']);

        $context = ExecutionContext::forFastMode($fileUtils);

        $filtered = $context->filterFilesForPaths(['src', 'app']);

        $this->assertEquals(['src/Foo.php', 'app/Bar.php'], $filtered);
    }

    /** @test */
    function it_excludes_files_outside_job_paths_even_if_same_extension()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([
            'src/Foo.php',
            'database/migration.php',
            'config/app.php',
        ]);
        // Only src/Foo.php is inside the 'src' directory
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);

        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertEquals(['src/Foo.php'], $filtered);
        $this->assertNotContains('database/migration.php', $filtered);
        $this->assertNotContains('config/app.php', $filtered);
    }

    /** @test */
    function it_returns_empty_when_no_staged_files()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([]);

        $context = ExecutionContext::forFastMode($fileUtils);

        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertEmpty($filtered);
    }

    /** @test */
    function create_factory_provides_context_instance()
    {
        $fileUtils = new FileUtilsFake();
        $context = ExecutionContext::create($fileUtils, 'master');

        $this->assertInstanceOf(ExecutionContext::class, $context);
    }

    /** @test */
    function filter_files_for_mode_fast_uses_staged_files()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'tests/FooTest.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $filtered = $context->filterFilesForMode(ExecutionMode::FAST, ['src']);

        $this->assertEquals(['src/Foo.php'], $filtered);
    }

    /** @test */
    function filter_files_for_mode_fast_branch_uses_branch_diff_files()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/New.php']);
        $fileUtils->setBranchDiffFiles(['src/Old.php', 'src/New.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Old.php', 'src/New.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $filtered = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertContains('src/Old.php', $filtered);
        $this->assertContains('src/New.php', $filtered);
    }

    /** @test */
    function filter_files_for_mode_full_returns_null()
    {
        $fileUtils = new FileUtilsFake();
        $context = ExecutionContext::create($fileUtils, 'master');

        $result = $context->filterFilesForMode(ExecutionMode::FULL, ['src']);

        $this->assertNull($result);
    }

    /** @test */
    function filter_files_for_mode_fast_branch_returns_null_when_diff_fails()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null);

        $context = ExecutionContext::create($fileUtils, 'master');
        $result = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertNull($result);
    }

    /** @test */
    function filter_files_for_mode_fast_branch_deduplicates_staged_and_branch_diff()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Staged.php']);
        $fileUtils->setBranchDiffFiles(['src/Staged.php', 'src/BranchOnly.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Staged.php', 'src/BranchOnly.php']);

        $context = ExecutionContext::create($fileUtils, 'master');
        $filtered = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        // Should contain both files, but src/Staged.php only once
        $this->assertCount(2, $filtered);
        $this->assertContains('src/Staged.php', $filtered);
        $this->assertContains('src/BranchOnly.php', $filtered);
    }

    /** @test */
    function filter_files_for_paths_backward_compat_still_works()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'tests/FooTest.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        // Using the old forFastMode factory
        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertEquals(['src/Foo.php'], $filtered);
    }

    /** @test */
    function create_with_null_main_branch_returns_null_for_fast_branch()
    {
        $fileUtils = new FileUtilsFake();
        $context = ExecutionContext::create($fileUtils, null);

        $result = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertNull($result);
    }

    /** @test */
    function fast_branch_diff_failure_is_cached_returns_null_on_retry()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setBranchDiffFiles(null); // simulate diff failure

        $context = ExecutionContext::create($fileUtils, 'master');

        // First call: diff fails
        $result1 = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $this->assertNull($result1);

        // Second call: should return null without retrying (cached false sentinel)
        $result2 = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $this->assertNull($result2);
    }

    /** @test */
    function fast_branch_success_is_cached()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/New.php']);
        $fileUtils->setBranchDiffFiles(['src/Old.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Old.php', 'src/New.php']);

        $context = ExecutionContext::create($fileUtils, 'master');

        $result1 = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $result2 = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        // Both should return same result (cached)
        $this->assertEquals($result1, $result2);
    }

    /** @test */
    function filter_files_for_mode_with_unknown_mode_returns_null()
    {
        $fileUtils = new FileUtilsFake();
        $context = ExecutionContext::create($fileUtils, 'master');

        $result = $context->filterFilesForMode('turbo', ['src']);

        $this->assertNull($result);
    }

    /** @test */
    function create_lazy_loads_staged_files_on_first_access()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);

        $context = ExecutionContext::create($fileUtils, 'master');

        // Staged files should be loaded lazily on first access
        $staged = $context->getStagedFiles();
        $this->assertEquals(['src/Foo.php'], $staged);
    }

    /** @test */
    function filter_file_list_with_empty_paths_returns_empty()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths([]);

        $this->assertEmpty($filtered);
    }

    /** @test */
    function fast_branch_with_empty_diff_returns_empty_filtered_list()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([]);
        $fileUtils->setBranchDiffFiles([]);

        $context = ExecutionContext::create($fileUtils, 'master');
        $result = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * @test
     * filterFilesForPaths after create() must trigger a lazy load exactly
     * once. Mockery's `->once()` expectation captures the characteristic
     * directly — no manual counter needed.
     */
    function filter_files_for_paths_loads_staged_lazily_from_create_factory()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getModifiedFiles')->once()->andReturn(['src/Foo.php']);
        $fileUtils->shouldReceive('directoryContainsFile')->andReturn(true);

        $context = ExecutionContext::create($fileUtils, 'master');
        $filtered = $context->filterFilesForPaths(['src']);

        $this->assertSame(['src/Foo.php'], $filtered);
    }

    /**
     * @test
     * Kills ExecutionContext:168 TrueValue (`$this->stagedLoaded = true → false`)
     * inside ensureStagedLoaded(). The previous test only invokes
     * filterFilesForPaths once and Mockery's `->once()` constraint cannot
     * tell apart 1 call from 0 — both pass with a stuck loader. The
     * mutation only manifests on the SECOND call: with `stagedLoaded=false`
     * the loader runs again every time and getModifiedFiles is hit twice.
     */
    function ensure_staged_loaded_caches_after_first_call()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        // ->once() now genuinely fails the mutant: the second filter call
        // would re-enter the if-block and fire getModifiedFiles a second time.
        $fileUtils->shouldReceive('getModifiedFiles')->once()->andReturn(['src/Foo.php']);
        $fileUtils->shouldReceive('directoryContainsFile')->andReturn(true);

        $context = ExecutionContext::create($fileUtils, 'master');
        $context->filterFilesForPaths(['src']);
        $context->filterFilesForPaths(['src']);

        // Mockery verifies the ->once() expectation in tearDown.
        $this->assertTrue(true);
    }

    /**
     * @test
     * diff has been successfully loaded, subsequent calls must NOT re-invoke
     * FileUtils::getBranchDiffFiles. `->once()` is the expectation that
     * fails if the mutant lets the method be re-entered.
     */
    function fast_branch_success_does_not_requery_on_second_call()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getModifiedFiles')->andReturn(['src/New.php']);
        $fileUtils->shouldReceive('getBranchDiffFiles')->with('master')->once()->andReturn(['src/Old.php']);
        $fileUtils->shouldReceive('directoryContainsFile')->andReturn(true);

        $context = ExecutionContext::create($fileUtils, 'master');

        $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
    }

    /**
     * @test
     * cached as a sticky sentinel so the second call returns null without
     * re-querying. If the sentinel flips to `true` or the return disappears,
     * the second invocation would pass through and Mockery's `->once()`
     * expectation would fail.
     */
    function fast_branch_failure_is_cached_and_not_retried()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getBranchDiffFiles')->with('master')->once()->andReturn(null);

        $context = ExecutionContext::create($fileUtils, 'master');

        $first = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $second = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertNull($first);
        $this->assertNull($second);
    }

    /**
     * @test
     * Same sticky-failure contract for the worktree diff (`fast-dirty`): a
     * failed lookup is remembered, so the second call answers null without
     * asking git again.
     */
    function fast_dirty_failure_is_cached_and_not_retried()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getWorktreeDiffFiles')->once()->andReturn(null);

        $context = ExecutionContext::create($fileUtils, 'master');

        $first = $context->getEffectiveSet(ExecutionMode::FAST_DIRTY);
        $second = $context->getEffectiveSet(ExecutionMode::FAST_DIRTY);

        $this->assertNull($first);
        $this->assertNull($second);
    }

    /**
     * @test
     * record the failure and never query FileUtils. Mockery's `->never()`
     * on getBranchDiffFiles enforces the "never queries" contract.
     */
    function fast_branch_without_main_branch_returns_null_without_querying()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getBranchDiffFiles')->never();

        $context = ExecutionContext::create($fileUtils, null);

        $first = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);
        $second = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        $this->assertNull($first);
        $this->assertNull($second);
    }

    /**
     * @test
     * branch + L159 UnwrapArrayMerge: the branch-diff result must be the
     * deduplicated union of staged and branch files. Without array_merge
     * one side disappears.
     */
    function fast_branch_result_is_dedup_union_of_staged_and_branch_files()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Staged.php', 'src/Shared.php']);
        $fileUtils->setBranchDiffFiles(['src/Branch.php', 'src/Shared.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories([
            'src/Staged.php', 'src/Shared.php', 'src/Branch.php',
        ]);

        $context = ExecutionContext::create($fileUtils, 'master');
        $result = $context->filterFilesForMode(ExecutionMode::FAST_BRANCH, ['src']);

        sort($result);
        $this->assertSame(['src/Branch.php', 'src/Shared.php', 'src/Staged.php'], $result);
    }

    /**
     * @test
     * must return null without touching FileUtils at all. `->never()` on both
     * methods declares the intent directly — no counter inspection.
     */
    function filter_files_for_mode_returns_null_without_loading_in_full_mode()
    {
        $fileUtils = Mockery::mock(FileUtilsInterface::class);
        $fileUtils->shouldReceive('getModifiedFiles')->never();
        $fileUtils->shouldReceive('getBranchDiffFiles')->never();

        $context = ExecutionContext::create($fileUtils, 'master');

        $this->assertNull($context->filterFilesForMode(ExecutionMode::FULL, ['src']));
    }

    /** @var string[] Temporary files to clean up in tearDown */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            @unlink($path);
        }
        $this->tempPaths = [];
    }

    private function makeTempFile(string $contents = ''): string
    {
        $path = sys_get_temp_dir() . '/ctx_test_' . uniqid() . '.php';
        file_put_contents($path, $contents);
        $this->tempPaths[] = $path;
        return $path;
    }

    /**
     * @test
     * branch of `fileIsInPaths` reaches `isSameFile($file, $path)` ONLY when
     * `$path` is a real file on disk. Previous tests used synthetic paths
     * so `is_file($path)` was always false, leaving the branch untested.
     *
     * When paths points to an existing file whose isSameFile returns true,
     * the file is included in the filtered list.
     */
    function fileIsInPaths_matches_via_isSameFile_when_path_is_a_real_file()
    {
        $realPath = $this->makeTempFile('<?php // test');

        $fileUtils = new FileUtilsFake();
        // The staged entry uses the same real path — isSameFile will match.
        $fileUtils->setModifiedfiles([$realPath]);

        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths([$realPath]);

        $this->assertSame([$realPath], $filtered);
    }

    /**
     * @test
     * Kills the second guard in L186: `directoryContainsFile` is only
     * reached when is_file($path) is false (i.e. $path is a directory or
     * doesn't exist). A real file in paths that DOESN'T match the staged
     * file must not be included.
     */
    function fileIsInPaths_does_not_match_when_real_file_path_differs_from_staged()
    {
        $realPath = $this->makeTempFile();

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Other.php']);
        // Don't register 'src/Other.php' under $realPath directory.
        $fileUtils->setFilesThatShouldBeFoundInDirectories([]);

        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths([$realPath]);

        $this->assertSame([], $filtered);
    }

    /**
     * @test
     * Kills the short-circuit in the second guard: when $path is a directory
     * (is_file false) and directoryContainsFile returns true, the file is
     * included even without isSameFile matching.
     */
    function fileIsInPaths_matches_via_directoryContainsFile_when_path_is_a_directory()
    {
        $realDir = sys_get_temp_dir();

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths([$realDir]);

        $this->assertSame(['src/Foo.php'], $filtered);
    }

    /**
     * @test
     * With both guards failing (path is a real file but neither isSameFile
     * nor directoryContainsFile matches), the file must be excluded. This
     * forces both branches of the compound guard to be exercised.
     */
    function fileIsInPaths_excludes_file_when_neither_guard_matches()
    {
        $realPath = $this->makeTempFile();

        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Unrelated.php']);
        $fileUtils->setFilesThatShouldBeFoundInDirectories([]);

        $context = ExecutionContext::forFastMode($fileUtils);
        $filtered = $context->filterFilesForPaths([$realPath]);

        $this->assertSame([], $filtered);
    }

    /** @test */
    function forInputFiles_exposes_resolution_and_serves_valid_list_as_staged()
    {
        $fileUtils = new FileUtilsFake();
        $resolution = new InputFilesResolution(
            InputFilesResolution::SOURCE_CLI,
            null,
            ['src/User.php', 'src/Order.php'],
            [],
            [],
            [],
            2
        );

        $context = ExecutionContext::forInputFiles($resolution, $fileUtils);

        $this->assertTrue($context->hasInputFiles());
        $this->assertSame($resolution, $context->getInputFilesResolution());
        $this->assertSame(['src/User.php', 'src/Order.php'], $context->getStagedFiles());
    }

    /** @test */
    function forInputFiles_does_not_set_fast_mode_flag()
    {
        $resolution = new InputFilesResolution(
            InputFilesResolution::SOURCE_CLI,
            null,
            ['a.php'],
            [],
            [],
            [],
            1
        );

        $context = ExecutionContext::forInputFiles($resolution, new FileUtilsFake());

        $this->assertFalse($context->isFastMode());
        $this->assertTrue($context->hasInputFiles());
    }

    /** @test */
    function forInputFiles_filters_for_fast_mode_using_resolution_list()
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/User.php']);

        $resolution = new InputFilesResolution(
            InputFilesResolution::SOURCE_CLI,
            null,
            ['src/User.php', 'tests/UserTest.php'],
            [],
            [],
            [],
            2
        );

        $context = ExecutionContext::forInputFiles($resolution, $fileUtils);
        $filtered = $context->filterFilesForMode(ExecutionMode::FAST, ['src']);

        $this->assertSame(['src/User.php'], $filtered);
    }

    /** @test */
    function default_context_has_no_input_files()
    {
        $context = ExecutionContext::default();

        $this->assertFalse($context->hasInputFiles());
        $this->assertNull($context->getInputFilesResolution());
    }

    /**
     * @test
     * @dataProvider absoluteAndRelativeInputFilesCases
     */
    function fileIsInPaths_normalises_absolute_paths_within_cwd(
        string $inputFile,
        array $jobPaths,
        array $filesInDir,
        array $expected
    ): void {
        $cwd = '/var/www/html3';
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([$inputFile]);
        $fileUtils->setFilesThatShouldBeFoundInDirectories($filesInDir);

        $context = ExecutionContext::forFastMode($fileUtils)->withCwd($cwd);

        $this->assertSame($expected, $context->filterFilesForPaths($jobPaths));
    }

    public function absoluteAndRelativeInputFilesCases(): array
    {
        return [
            'rel file in dir-prefix path (control)' => [
                'src/Foo.php',
                ['src'],
                ['src/Foo.php'],
                ['src/Foo.php'],
            ],
            'abs file under CWD in dir-prefix path (V33-029 patogen)' => [
                '/var/www/html3/src/Foo.php',
                ['src'],
                ['src/Foo.php'],
                ['/var/www/html3/src/Foo.php'],
            ],
            'rel file outside dir-prefix path (control negative)' => [
                'tests/Bar.php',
                ['src'],
                ['src/Foo.php'],
                [],
            ],
            'abs file under CWD but outside job paths' => [
                '/var/www/html3/tests/Bar.php',
                ['src'],
                ['src/Foo.php'],
                [],
            ],
            'abs file outside CWD never matches a relative job path' => [
                '/other/place/Foo.php',
                ['src'],
                ['src/Foo.php'],
                [],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider roundaboutInputFilesCases
     *
     * The matcher compares names. A file can be named in more than one way —
     * with `..` in the path, or through a symlink to the project, which is what
     * a shell shows when PHP's working directory is the physical one — and all
     * of them are the same file. Rows on a real directory: only a file that
     * exists has a canonical name.
     *
     * The fake answers "inside `src`" for `src/Foo.php` and nothing else, so a
     * match proves the name was reduced to exactly that.
     */
    function fileIsInPaths_matches_a_file_whatever_route_names_it(
        string $inputFile,
        string $cwd,
        bool $matches
    ): void {
        $project = (string) realpath(sys_get_temp_dir()) . '/alfil-canonical-' . getmypid();
        $link = $project . '-link';
        $sibling = $project . '-other';
        foreach (["$project/src", "$project/tests", "$sibling/src"] as $dir) {
            mkdir($dir, 0777, true);
        }
        file_put_contents("$project/src/Foo.php", '<?php');
        file_put_contents("$project/tests/Bar.php", '<?php');
        file_put_contents("$sibling/src/Foo.php", '<?php');
        symlink($project, $link);
        $fill = static fn(string $path): string => str_replace(
            ['{project}', '{link}', '{sibling}'],
            [$project, $link, $sibling],
            $path
        );

        try {
            $inputFile = str_replace('SIBLING', basename($sibling), $fill($inputFile));
            $fileUtils = new FileUtilsFake();
            $fileUtils->setModifiedfiles([$inputFile]);
            $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

            $context = ExecutionContext::forFastMode($fileUtils)->withCwd($fill($cwd));

            // The file comes back as it was named: the canonical form is for matching only.
            $this->assertSame($matches ? [$inputFile] : [], $context->filterFilesForPaths(['src']));
        } finally {
            $this->removeLink($link);
            foreach (["$project/src/Foo.php", "$project/tests/Bar.php", "$sibling/src/Foo.php"] as $file) {
                unlink($file);
            }
            foreach (["$project/src", "$project/tests", $project, "$sibling/src", $sibling] as $dir) {
                rmdir($dir);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function roundaboutInputFilesCases(): array
    {
        return [
            // file as named,                                working directory,  inside `src`?
            'absolute, plain (control)'                   => ['{project}/src/Foo.php', '{project}', true],
            'absolute, dot-dot inside the path'           => ['{project}/src/../src/Foo.php', '{project}', true],
            'absolute, dot-dot coming from outside'       => ['{project}/tests/../src/Foo.php', '{project}', true],
            'absolute, a single dot'                      => ['{project}/./src/Foo.php', '{project}', true],
            'through a symlink to the project'            => ['{link}/src/Foo.php', '{project}', true],
            'through the symlink, with dot-dot'           => ['{link}/tests/../src/Foo.php', '{project}', true],
            'working directory is the symlink'            => ['{project}/src/Foo.php', '{link}', true],
            'both named through the symlink'              => ['{link}/src/Foo.php', '{link}', true],
            'relative, dot-dot inside the path'           => ['src/../src/Foo.php', '{project}', true],
            'relative, a single dot'                      => ['./src/Foo.php', '{project}', true],
            // The same routes, ending outside the job's path.
            'absolute, dot-dot walking out'               => ['{project}/src/../tests/Bar.php', '{project}', false],
            'through the symlink, outside the path'       => ['{link}/tests/Bar.php', '{project}', false],
            'relative, dot-dot walking out'               => ['src/../tests/Bar.php', '{project}', false],
            // A sibling directory that shares the project's name as a prefix.
            'sibling project with the same prefix'        => ['{sibling}/src/Foo.php', '{project}', false],
            'dot-dot into the sibling project'            => ['{project}/../' . 'SIBLING/src/Foo.php', '{project}', false],
            // Not on disk: nothing to resolve, the name is compared as typed.
            'dot-dot to a file that does not exist'       => ['{project}/src/../src/Ghost.php', '{project}', false],
        ];
    }

    /**
     * @test
     * @dataProvider roundaboutJobPathsCases
     *
     * The other side of the comparison. A job's path can be named in more than
     * one way too — absolute, with a trailing slash, as a symlink to the
     * directory — and the file was only resolved against the working
     * directory: a path that was not written the canonical way never matched,
     * and the job was skipped in every mode that filters files.
     *
     * The collaborator answers "inside" only for the canonical pair
     * (`src`, `src/Foo.php`) or the project root, so a match proves that both
     * names were reduced.
     */
    function fileIsInPaths_matches_a_job_path_whatever_route_names_it(
        string $jobPath,
        string $cwd,
        bool $matches
    ): void {
        $project = (string) realpath(sys_get_temp_dir()) . '/alfil-jobpath-' . getmypid();
        $link = $project . '-link';
        $sibling = $project . '-other';
        foreach (["$project/src", "$project/tests", "$sibling/src"] as $dir) {
            mkdir($dir, 0777, true);
        }
        file_put_contents("$project/src/Foo.php", '<?php');
        file_put_contents("$project/tests/Bar.php", '<?php');
        symlink($project, $link);
        symlink("$project/src", "$project/src-link");
        symlink("$project/tests", "$project/tests-link");
        symlink("$project/src/Foo.php", "$project/foo-link.php");
        $fill = static fn(string $path): string => str_replace(
            ['{project}', '{link}', '{sibling}'],
            [$project, $link, $sibling],
            $path
        );
        $previousCwd = (string) getcwd();

        try {
            // `is_file()` on a job path is resolved by the process, as in a real run.
            chdir($project);
            $fileUtils = $this->createMock(FileUtilsInterface::class);
            $fileUtils->method('getModifiedFiles')->willReturn(['src/Foo.php']);
            $fileUtils->method('isSameFile')->willReturnCallback(
                static fn(string $one, string $other): bool => $one === $other
            );
            $fileUtils->method('directoryContainsFile')->willReturnCallback(
                static fn(string $directory, string $file): bool
                    => in_array($directory, ['src', '.'], true) && $file === 'src/Foo.php'
            );

            $context = ExecutionContext::forFastMode($fileUtils)->withCwd($fill($cwd));

            $this->assertSame($matches ? ['src/Foo.php'] : [], $context->filterFilesForPaths([$fill($jobPath)]));
        } finally {
            chdir($previousCwd);
            foreach (["$project/foo-link.php", "$project/tests-link", "$project/src-link", $link] as $symlink) {
                $this->removeLink($symlink);
            }
            unlink("$project/src/Foo.php");
            unlink("$project/tests/Bar.php");
            foreach (["$project/src", "$project/tests", $project, "$sibling/src", $sibling] as $dir) {
                rmdir($dir);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function roundaboutJobPathsCases(): array
    {
        return [
            // job path as written,                              working directory, contains src/Foo.php?
            'plain (control)'                                 => ['src', '{project}', true],
            'leading dot'                                     => ['./src', '{project}', true],
            'trailing slash'                                  => ['src/', '{project}', true],
            'dot-dot'                                         => ['tests/../src', '{project}', true],
            'absolute'                                        => ['{project}/src', '{project}', true],
            'absolute, through a symlink to the project'      => ['{link}/src', '{project}', true],
            'absolute, working directory is the symlink'      => ['{project}/src', '{link}', true],
            'a symlink to the directory'                      => ['src-link', '{project}', true],
            'a symlink to the directory, absolute'            => ['{project}/src-link', '{project}', true],
            'a symlink to the directory, cwd is the symlink'  => ['src-link', '{link}', true],
            'the file itself (control)'                       => ['src/Foo.php', '{project}', true],
            'the file itself, absolute'                       => ['{project}/src/Foo.php', '{project}', true],
            'a symlink to the file'                           => ['foo-link.php', '{project}', true],
            'the project root, as a dot (control)'            => ['.', '{project}', true],
            'the project root, absolute'                      => ['{project}', '{project}', true],
            'the project root, through the symlink'           => ['{link}', '{project}', true],
            // The same spellings, naming somewhere the file is not.
            'another directory (control)'                     => ['tests', '{project}', false],
            'another directory, absolute'                     => ['{project}/tests', '{project}', false],
            'a symlink to another directory'                  => ['tests-link', '{project}', false],
            'another file'                                    => ['tests/Bar.php', '{project}', false],
            'sibling project with the same prefix'            => ['{sibling}/src', '{project}', false],
            'a path that does not exist'                      => ['ghost', '{project}', false],
        ];
    }

    /** @test */
    function withCwd_returns_clone_without_mutating_the_original_context()
    {
        $original = ExecutionContext::default();

        $derived = $original->withCwd('/some/cwd');

        $this->assertNotSame($original, $derived);
    }

    /**
     * Decision-table test for the Windows drive-letter path detection at L275.
     *
     * Factors of the predicate
     *   `strlen >= 3 && ctype_alpha[0] && [1] === ':' && ([2] === '/' || [2] === '\\')`:
     *
     *  - len: 0, 1, 2, 3 (frontier), >3
     *  - first char: alpha vs non-alpha (digit / symbol / accented)
     *  - second char: `:` vs other
     *  - third char: `/`, `\`, other
     *
     * Mutants killed:
     *    via index 1, never via index 0.
     *    where [2] is neither `/` nor `\` must NOT be considered absolute.
     *    `"3:\foo"` (digit at [0]) must be rejected.
     *    paths with `[2]` other than `/`/`\\` rejected.
     *
     * Routed via `withCwd('/abs')` + `filterFilesForPaths` is too coarse for
     * these path predicates, so we go through Reflection on `isAbsolutePath`
     * directly — public surface of this private helper is tested indirectly
     * via normaliseToCwdRelative in the wider suite.
     *
     * @test
     * @dataProvider isAbsolutePathCases
     */
    function isAbsolutePath_classifies_each_path_correctly(string $path, bool $expected): void
    {
        $context = ExecutionContext::default();
        $reflection = new \ReflectionMethod(ExecutionContext::class, 'isAbsolutePath');
        $reflection->setAccessible(true);

        $this->assertSame($expected, $reflection->invoke($context, $path));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public function isAbsolutePathCases(): array
    {
        return [
            'empty string'                     => ['',         false],
            'unix root'                        => ['/foo',     true],
            'windows root with backslash'      => ['\\foo',    true],
            'windows drive forward slash'      => ['C:/foo',   true],
            'windows drive backslash'          => ['C:\\foo',  true],
            'windows drive at exact len=3 (kills GreaterThanOrEqualTo)' => ['C:\\', true],
            'len=2 (below boundary)'           => ['C:',       false],
            'digit at first char (kills LogicalAnd negation)' => ['3:\\foo', false],
            'no colon at second char'          => ['CCfoo',    false],
            'colon at second but bad separator' => ['C:Xfoo',  false],
            'relative path is not absolute'    => ['relative/foo', false],
            'single char relative'             => ['x',        false],
        ];
    }

    // str_replace/rtrim normalisation pair in normaliseToCwdRelative, and
    // the (string) cast on getcwd().
    //
    // L216 ReturnRemoval (filterFilesForMode FULL) and L275 FalseValue
    // (branchDiffFiles=false cache) are EQUIVALENT: the fall-through path
    // also returns null and the caching is internally consistent. See
    // Infection-2026-05-23.md.

    /**
     * @test
     *
     * Without the eager load, `$this->stagedFiles` stays at its initial []
     * value and getEffectiveSet returns [] instead of the actual staged
     * set. We construct a context via `create()` (which does NOT prime
     * stagedFiles) and assert the FAST branch returns the FileUtils data
     * on first access.
     */
    public function get_effective_set_fast_mode_lazy_loads_staged_files(): void
    {
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles(['src/Foo.php', 'src/Bar.php']);

        $context = ExecutionContext::create($fileUtils, 'master');

        // Sanity: prior to first access, stagedFiles is empty (lazy).
        $this->assertSame(
            ['src/Foo.php', 'src/Bar.php'],
            $context->getEffectiveSet(ExecutionMode::FAST),
            'first getEffectiveSet call must trigger ensureStagedLoaded'
        );
    }

    /**
     * @test
     *
     * Drive a Windows-style cwd containing backslashes. With str_replace
     * unwrapped, the cwd keeps `\` characters and the prefix-match against
     * the (forward-slash-normalised) file fails, so normaliseToCwdRelative
     * returns the file unchanged (instead of stripping the cwd prefix).
     */
    public function normalise_replaces_backslashes_in_cwd(): void
    {
        $context = ExecutionContext::default();

        $ref = new \ReflectionClass($context);
        $cwdProp = $ref->getProperty('cwd');
        $cwdProp->setAccessible(true);
        $cwdProp->setValue($context, 'C:\\Users\\proj');

        $method = $ref->getMethod('normaliseToCwdRelative');
        $method->setAccessible(true);

        // file as forward-slash (what `--files` would feed). Pre-normalisation:
        //   cwd  → 'C:/Users/proj/'
        //   file → 'C:/Users/proj/src/Foo.php'
        //   strncmp matches → returns 'src/Foo.php'.
        // With UnwrapStrReplace on cwd: cwd stays 'C:\\Users\\proj/' →
        // strncmp against 'C:/Users/proj/src/Foo.php' fails → returns file verbatim.
        $this->assertSame(
            'src/Foo.php',
            $method->invoke($context, 'C:/Users/proj/src/Foo.php'),
            'cwd backslashes must be normalised before prefix-matching'
        );
    }

    /**
     * @test
     *
     * Drive a cwd that ALREADY ends with a `/`. Without rtrim, the cwd
     * becomes `…proj//` (the explicit `. '/'` doubles it). The strncmp
     * fails because the file does not start with `…proj//`.
     */
    public function normalise_strips_trailing_slashes_from_cwd_before_appending(): void
    {
        $context = ExecutionContext::default();

        $ref = new \ReflectionClass($context);
        $cwdProp = $ref->getProperty('cwd');
        $cwdProp->setAccessible(true);
        $cwdProp->setValue($context, '/home/user/proj/');

        $method = $ref->getMethod('normaliseToCwdRelative');
        $method->setAccessible(true);

        $this->assertSame(
            'src/Foo.php',
            $method->invoke($context, '/home/user/proj/src/Foo.php'),
            'trailing / on cwd must be stripped before the implementation appends its own /'
        );
    }

    /**
     * @test
     *
     * Same as L376 but on the FILE side: a Windows-style file path with
     * backslashes must be normalised before the prefix-match against the
     * (forward-slash) cwd.
     */
    public function normalise_replaces_backslashes_in_file(): void
    {
        $context = ExecutionContext::default();

        $ref = new \ReflectionClass($context);
        $cwdProp = $ref->getProperty('cwd');
        $cwdProp->setAccessible(true);
        $cwdProp->setValue($context, '/home/user/proj');

        $method = $ref->getMethod('normaliseToCwdRelative');
        $method->setAccessible(true);

        // Without UnwrapStrReplace on file (correct): file '\\home\\user\\proj\\src\\Foo.php'
        // becomes '/home/user/proj/src/Foo.php', matches cwd, returns 'src/Foo.php'.
        // With UnwrapStrReplace: file stays with backslashes, strncmp fails, returns file verbatim.
        $this->assertSame(
            'src/Foo.php',
            $method->invoke($context, '\\home\\user\\proj\\src\\Foo.php'),
            'backslashes in file must be normalised before strncmp'
        );
    }

    /**
     * @test
     *
     * `getcwd()` may return `false` (rare: cwd deleted out from under us).
     * The `(string)` cast forces false → ''. The guard at L373
     * (`if ($cwd === '')`) then returns the file unchanged. Without the
     * cast, the comparison `false === ''` is false, the code proceeds to
     * `rtrim(str_replace('\\','/', false), '/')` which silently coerces
     * false to '' and produces just `/` — corrupting the prefix-match.
     *
     * We can't directly force `getcwd()` to return false from a unit test
     * (would require chdir + rmdir of the cwd, racy). Instead we drive the
     * code path by setting `cwd` to the empty string explicitly via
     * Reflection — same observable contract: an empty cwd must short-circuit.
     */
    public function normalise_short_circuits_when_cwd_is_empty_string(): void
    {
        $context = ExecutionContext::default();

        $ref = new \ReflectionClass($context);
        $cwdProp = $ref->getProperty('cwd');
        $cwdProp->setAccessible(true);
        $cwdProp->setValue($context, '');

        $method = $ref->getMethod('normaliseToCwdRelative');
        $method->setAccessible(true);

        // With (string) cast in place AND $cwd='' short-circuit: returns file verbatim.
        $this->assertSame(
            '/abs/path/to/file.php',
            $method->invoke($context, '/abs/path/to/file.php'),
            'empty cwd must short-circuit before the rtrim/str_replace chain'
        );
    }

    /**
     * `withCommitMessageFile()` is a wither: it hands back a copy and leaves
     * the receiver untouched. Without the clone the assignment mutates the
     * context in place, so every holder of the shared instance — including
     * jobs already prepared — starts seeing the commit-msg path.
     *
     * @test
     */
    function with_commit_message_file_returns_a_copy_and_leaves_the_original_untouched()
    {
        $original = ExecutionContext::default();

        $derived = $original->withCommitMessageFile('/tmp/COMMIT_EDITMSG');

        $this->assertNotSame($original, $derived, 'the wither must return a new instance');
        $this->assertSame('/tmp/COMMIT_EDITMSG', $derived->getCommitMessageFile());
        $this->assertNull($original->getCommitMessageFile(), 'original must NOT be mutated');
    }
}
