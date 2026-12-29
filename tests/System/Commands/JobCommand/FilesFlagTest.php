<?php

declare(strict_types=1);

namespace Tests\System\Commands\JobCommand;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;

/**
 * System-level coverage of `job --files / --files-from / --exclude-pattern`.
 * Spec: spec-design-files-flag.md AC-002, §5.4, §5.8.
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

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows([])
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

        file_put_contents(self::TESTS_PATH . '/src/User.php', '<?php // user');
    }

    /** @test */
    public function exits_with_error_for_mutually_exclusive_flags(): void
    {
        $manifest = self::TESTS_PATH . '/list.txt';
        file_put_contents($manifest, self::TESTS_PATH . "/src/User.php\n");

        $this->artisan(
            "job lint_src --files=" . self::TESTS_PATH . "/src/User.php --files-from=$manifest --config=$this->configPath"
        )->assertExitCode(1)
        ->containsStringInOutput('mutually exclusive');
    }

    /** @test */
    public function runs_job_with_explicit_file(): void
    {
        $this->artisan(
            "job lint_src --files=" . self::TESTS_PATH . "/src/User.php --config=$this->configPath"
        )->assertExitCode(0);

        $this->assertSame(self::TESTS_PATH . "/src/User.php\n", file_get_contents(self::TESTS_PATH . '/seen'));
    }

    /** @test */
    public function exits_with_error_for_all_invalid_paths(): void
    {
        $this->artisan(
            "job lint_src --files=ghost.php --config=$this->configPath"
        )->assertExitCode(1)
        // Error routed to STDERR (EmitsStderr), kept off stdout by design (BUG-5).
        ->notContainsStringInOutput('all input files are invalid');
    }

    /** @test */
    public function exits_with_error_for_exclude_pattern_without_input(): void
    {
        $this->artisan(
            "job lint_src --exclude-pattern='**/*Test.php' --config=$this->configPath"
        )->assertExitCode(1)
        // Error routed to STDERR (EmitsStderr), kept off stdout by design (BUG-5).
        ->notContainsStringInOutput('--exclude-pattern requires --files or --files-from');
    }
}
