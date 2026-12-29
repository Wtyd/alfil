<?php

declare(strict_types=1);

namespace Tests\System\Commands\FlowCommand;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;

/**
 * System-level coverage of `flow --files / --files-from / --exclude-pattern`.
 * Spec: spec-design-files-flag.md §5.1, §5.2, §5.4, §5.7, §5.8.
 */
class FilesFlagTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();
        // With the empty FileUtilsFake no file is within the paths of the job, and it never runs.
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        // Build a v3 config with one accelerable custom job.
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    // The files go at the end: `seen` has the ones that it was given.
                    'script'      => 'echo >> ' . self::TESTS_PATH . '/seen',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();

        // A real PHP file the user can target.
        file_put_contents(self::TESTS_PATH . '/src/User.php', '<?php // user');
    }

    /** @test */
    public function exits_with_error_when_files_and_files_from_are_combined(): void
    {
        $manifest = self::TESTS_PATH . '/list.txt';
        file_put_contents($manifest, self::TESTS_PATH . "/src/User.php\n");

        $this->artisan(
            "flow qa --files=" . self::TESTS_PATH . "/src/User.php --files-from=$manifest --config=$this->configPath"
        )->assertExitCode(1)
        ->containsStringInOutput('mutually exclusive');
    }

    /** @test */
    public function exits_with_error_when_all_files_are_invalid(): void
    {
        $this->artisan(
            "flow qa --files=ghost1.php,ghost2.php --config=$this->configPath"
        )->assertExitCode(1)
        // The message is routed to STDERR (EmitsStderr) and kept off stdout by design
        // (BUG-5: structured payloads stay clean); assert it does not leak to stdout.
        ->notContainsStringInOutput('all input files are invalid');
    }

    /**
     * In a process of its own: `artisan()` loses stderr.
     *
     * @test
     * @dataProvider listsAndWhatIsSaidOfThem
     */
    public function what_is_dropped_from_the_list_is_said_on_stderr(string $flag, string $manifest, string $stderr): void
    {
        file_put_contents(self::TESTS_PATH . '/list.txt', $manifest);

        $process = new Process([PHP_BINARY, getcwd() . '/alfil', 'flow', 'qa', $flag, '--format=json', "--config=$this->configPath"]);
        $process->run();

        $this->assertSame([0, $stderr], [$process->getExitCode(), $process->getErrorOutput()]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public function listsAndWhatIsSaidOfThem(): array
    {
        $src = self::TESTS_PATH . '/src';
        $fromManifest = '--files-from=' . self::TESTS_PATH . '/list.txt';
        $gone = "⚠️  file '$src/gone.php' does not exist, skipping\n";

        return [
            'every file exists'                     => ["--files=$src/User.php", '', ''],
            'two files do not exist'                => [
                "--files=$src/gone.php,$src/User.php,$src/lost.php", '', $gone . str_replace('gone', 'lost', $gone),
            ],
            'a line of the manifest does not exist' => [$fromManifest, "$src/User.php\n$src/gone.php\n", $gone],
            'the manifest has a BOM'                => [
                $fromManifest, "\xEF\xBB\xBF$src/User.php\n", "⚠️  --files-from: UTF-8 BOM detected and stripped\n",
            ],
        ];
    }

    /** @test */
    public function exits_with_error_when_exclude_pattern_used_without_input(): void
    {
        $this->artisan(
            "flow qa --exclude-pattern='**/*Test.php' --config=$this->configPath"
        )->assertExitCode(1)
        // Error routed to STDERR (EmitsStderr), kept off stdout by design (BUG-5).
        ->notContainsStringInOutput('--exclude-pattern requires --files or --files-from');
    }

    /**
     * @test
     * BUG-8: when --exclude-pattern empties the list the flow no longer aborts
     * with exit 1. Accelerable jobs are skipped with reason "no input files
     * match its paths" and the run exits 0 if nothing else fails.
     */
    public function skips_accelerable_jobs_and_exits_zero_when_exclude_pattern_eliminates_all(): void
    {
        $this->artisan(
            "flow qa --files=" . self::TESTS_PATH . "/src/User.php --exclude-pattern='**/*.php' --config=$this->configPath"
        )->assertExitCode(0)
        ->containsStringInOutput('⏩ lint_src (');

        $this->assertFileDoesNotExist(self::TESTS_PATH . '/seen');
    }

    /** @test */
    public function exits_with_error_when_files_from_does_not_exist(): void
    {
        $this->artisan(
            "flow qa --files-from=missing.txt --config=$this->configPath"
        )->assertExitCode(1)
        // Error routed to STDERR (EmitsStderr), kept off stdout by design (BUG-5).
        ->notContainsStringInOutput("--files-from: file 'missing.txt' does not exist");
    }

    /**
     * @test
     * @dataProvider listsAndTheirCount
     */
    public function the_header_counts_the_files_of_the_list(string $files, string $count): void
    {
        file_put_contents(self::TESTS_PATH . '/src/Other.php', '<?php');

        $this->artisan("flow qa --files=$files --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("  Mode: files ($count)");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function listsAndTheirCount(): array
    {
        $src = self::TESTS_PATH . '/src';

        return [
            'one file'                           => ["$src/User.php", '1 input file'],
            'a directory with two'               => [$src, '2 input files'],
            'one file and two that do not exist' => ["$src/User.php,$src/gone.php,$src/lost.php", '1 input file, 2 invalid skipped'],
        ];
    }

    /** @test */
    public function runs_flow_with_files_from_manifest(): void
    {
        $manifest = self::TESTS_PATH . '/list.txt';
        file_put_contents($manifest, "# auto-generated\n" . self::TESTS_PATH . "/src/User.php\n");

        $this->artisan(
            "flow qa --files-from=$manifest --config=$this->configPath"
        )->assertExitCode(0);

        $this->assertSame(self::TESTS_PATH . "/src/User.php\n", file_get_contents(self::TESTS_PATH . '/seen'));
    }

    /** @test */
    public function dry_run_with_files_does_not_execute_anything(): void
    {
        $this->artisan(
            "flow qa --files=" . self::TESTS_PATH . "/src/User.php --dry-run --config=$this->configPath"
        )->assertExitCode(0)
        ->containsStringInOutput('echo >> ' . self::TESTS_PATH . '/seen ' . self::TESTS_PATH . '/src/User.php');

        $this->assertFileDoesNotExist(self::TESTS_PATH . '/seen');
    }
}
