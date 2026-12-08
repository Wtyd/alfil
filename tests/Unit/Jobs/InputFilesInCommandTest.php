<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Jobs\JobAbstract;
use Wtyd\Alfil\Jobs\PhpcsJob;
use Wtyd\Alfil\Jobs\PhpmdJob;
use Wtyd\Alfil\Utils\Platform;

/**
 * Where a job's paths come from decides how they enter the command line.
 *
 * | origin of the paths                         | in the command                |
 * |---------------------------------------------|-------------------------------|
 * | the configuration file (`paths`)            | as written: the user's shell  |
 * | the run (`--files`, `--fast*`, hook event)  | one quoted argument per file  |
 *
 * The three shapes a command takes: the generic one (paths last, space
 * separated), the custom job (paths after the script) and phpmd (one
 * comma-separated positional argument).
 *
 * Factor table: tests/Unit/Execution/factors-input-files.md
 * (section "Nombres de fichero con metacaracteres de shell").
 */
class InputFilesInCommandTest extends UnitTestCase
{
    private const FILES = ['src/Ok.php', 'src/q$(touch pwned).php', "src/it's.php", 'src/Foo (copy).php'];

    protected function setUp(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Asserts the POSIX quoting; cmd.exe has its own.');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function job(string $type, array $config, bool $fromTheRun): JobAbstract
    {
        $configuration = new JobConfiguration('job', $type, $config);
        if ($fromTheRun) {
            $configuration = $configuration->withInputFiles(self::FILES);
        }

        switch ($type) {
            case 'phpcs':
                return new PhpcsJob($configuration);
            case 'phpmd':
                return new PhpmdJob($configuration);
            default:
                return new CustomJob($configuration);
        }
    }

    /**
     * @test
     * @dataProvider commandShapes
     *
     * @param array<string, mixed> $config
     */
    public function files_of_the_run_enter_the_command_as_one_argument_each(
        string $type,
        array $config,
        string $expected
    ): void {
        $this->assertSame($expected, $this->job($type, $config, true)->buildCommand());
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public function commandShapes(): array
    {
        $q = "'src/q\$(touch pwned).php'";
        $s = "'src/it'\\''s.php'";
        $p = "'src/Foo (copy).php'";

        return [
            'generic (phpcs): paths last, space separated' => [
                'phpcs',
                ['executable-path' => 'phpcs', 'paths' => ['src']],
                "phpcs src/Ok.php $q $s $p",
            ],
            'custom: paths after the script' => [
                'custom',
                ['script' => 'sh lint.sh', 'paths' => ['src'], 'accelerable' => true],
                "sh lint.sh src/Ok.php $q $s $p",
            ],
            'phpmd: one comma-separated positional' => [
                'phpmd',
                ['executable-path' => 'phpmd', 'paths' => ['src'], 'rules' => 'unusedcode'],
                "phpmd src/Ok.php,$q,$s,$p ansi unusedcode",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider commandsFromConfiguredPaths
     *
     * `paths` in the configuration file is the user's own text for the shell —
     * a glob, a variable, quotes of their own. It is not touched.
     *
     * @param array<string, mixed> $config
     */
    public function configured_paths_enter_the_command_as_written(string $type, array $config, string $expected): void
    {
        $this->assertSame($expected, $this->job($type, $config, false)->buildCommand());
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public function commandsFromConfiguredPaths(): array
    {
        $paths = ['src/Module*/Domain', '$HOME/lib', '"My Dir"'];

        return [
            'generic (phpcs)' => [
                'phpcs',
                ['executable-path' => 'phpcs', 'paths' => $paths],
                'phpcs src/Module*/Domain $HOME/lib "My Dir"',
            ],
            'custom' => [
                'custom',
                ['script' => 'sh lint.sh', 'paths' => $paths],
                'sh lint.sh src/Module*/Domain $HOME/lib "My Dir"',
            ],
            'phpmd' => [
                'phpmd',
                ['executable-path' => 'phpmd', 'paths' => $paths, 'rules' => 'unusedcode'],
                'phpmd src/Module*/Domain,$HOME/lib,"My Dir" ansi unusedcode',
            ],
        ];
    }

    /** @test The files stay as they were named: the quoting is for the command line only. */
    public function the_job_still_reports_the_files_by_their_own_names(): void
    {
        $job = $this->job('phpcs', ['executable-path' => 'phpcs', 'paths' => ['src']], true);

        $this->assertSame(self::FILES, $job->getConfiguredPaths());
    }

    /** @test */
    public function with_input_files_marks_a_copy_and_leaves_the_original_alone(): void
    {
        $original = new JobConfiguration('job', 'phpcs', ['paths' => ['src']]);

        $filtered = $original->withInputFiles(['src/Ok.php']);

        $this->assertSame(['src/Ok.php'], $filtered->getPaths());
        $this->assertTrue($filtered->pathsAreInputFiles());
        $this->assertSame(['src'], $original->getPaths());
        $this->assertFalse($original->pathsAreInputFiles());
    }

    /** @test Replacing the paths by hand says nothing about where they come from. */
    public function with_paths_does_not_mark_them_as_input_files(): void
    {
        $configuration = (new JobConfiguration('job', 'phpcs', ['paths' => ['src']]))->withPaths(['lib']);

        $this->assertFalse($configuration->pathsAreInputFiles());
    }
}
