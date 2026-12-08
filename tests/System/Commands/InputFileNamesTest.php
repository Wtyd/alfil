<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Doubles\FileUtilsFake;
use Tests\Doubles\StdinReaderFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;
use Wtyd\Alfil\Utils\Platform;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * The files a run narrows a job down to are named by someone else: git
 * (`--fast*`), whoever wrote the list (`--files`, `--files-from`) or an AI
 * agent (`--hook-input`). Their names went into the job's command line as
 * they came, so a file called `q$(touch x).php` ran `touch x`, one called
 * `Foo (copy).php` was a shell syntax error and one with a space was two
 * arguments.
 *
 * The only job is a linter over `testsDir/src` that always fails and logs its
 * arguments, one per line: the log says what the tool really received. The
 * witness file is what an executed name would leave behind.
 *
 * Factor table: tests/Unit/Execution/factors-input-files.md
 * (section "Nombres de fichero con metacaracteres de shell").
 */
class InputFileNamesTest extends SystemTestCase
{
    private const WITNESS = 'alfil-input-file-name-witness';

    private string $root;

    private string $configPath;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();
        if (Platform::isWindows()) {
            $this->markTestSkipped('These names are not valid file names on Windows.');
        }

        $this->root = getcwd() . '/' . self::TESTS_PATH;
        $this->configPath = $this->root . '/githooks.php';
        $this->logPath = $this->root . '/job-args.log';

        @mkdir($this->root . '/src', 0777, true);
        file_put_contents(
            $this->root . '/lint.sh',
            "for arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> $this->logPath; done\necho boom\nexit 1\n"
        );

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows([
                'options' => ['processes' => 1],
                'lint'    => ['jobs' => ['lint_src']],
            ])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        @unlink(getcwd() . '/' . self::WITNESS);
        @unlink(getcwd() . '/b.php');

        parent::tearDown();
    }

    /**
     * Create the file and return its name relative to the working directory.
     */
    private function fileNamed(string $name): string
    {
        $relative = self::TESTS_PATH . '/src/' . str_replace('{witness}', self::WITNESS, $name);
        file_put_contents(getcwd() . '/' . $relative, '<?php');

        return $relative;
    }

    /**
     * @return string[]
     */
    private function jobArguments(): array
    {
        return is_file($this->logPath)
            ? explode("\n", trim((string) file_get_contents($this->logPath)))
            : [];
    }

    private function assertTheJobGotExactly(string $file): void
    {
        $this->assertSame([$file], $this->jobArguments());
        $this->assertFileDoesNotExist(getcwd() . '/' . self::WITNESS, 'The file name was executed by the shell.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function namesTheShellWouldNotReadAsOneWord(): array
    {
        return [
            'plain (control)'      => ['Ok.php'],
            'command substitution' => ['q$(touch {witness}).php'],
            'backticks'            => ['q`touch {witness}`.php'],
            'semicolons'           => ['a;touch {witness};b.php'],
            'ampersand'            => ['a&b.php'],
            'space'                => ['con espacio.php'],
            'parentheses'          => ['Foo (copy).php'],
            'single quote'         => ["it's.php"],
            'double quote'         => ['say "hi".php'],
        ];
    }

    /**
     * @test
     * @dataProvider namesTheShellWouldNotReadAsOneWord
     */
    public function a_file_named_with_files_reaches_the_tool_as_one_argument(string $name): void
    {
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $file = $this->fileNamed($name);

        $this->artisan('job', ['name' => 'lint_src', '--files' => $file, '--config' => $this->configPath])
            ->assertExitCode(1);

        $this->assertTheJobGotExactly($file);
    }

    /**
     * @test
     * @dataProvider namesTheShellWouldNotReadAsOneWord
     */
    public function a_file_listed_in_a_manifest_reaches_the_tool_as_one_argument(string $name): void
    {
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $file = $this->fileNamed($name);
        $manifest = $this->root . '/changed.txt';
        file_put_contents($manifest, "$file\n");

        $this->artisan('flow', ['name' => 'lint', '--files-from' => $manifest, '--config' => $this->configPath])
            ->assertExitCode(1);

        $this->assertTheJobGotExactly($file);
    }

    /**
     * @test
     * @dataProvider namesTheShellWouldNotReadAsOneWord
     *
     * The name an agent sends: whatever it just wrote to disk.
     */
    public function the_file_of_a_hook_event_reaches_the_tool_as_one_argument(string $name): void
    {
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $file = getcwd() . '/' . $this->fileNamed($name);
        $this->app->instance(StdinReader::class, new StdinReaderFake((string) json_encode([
            'hook_event_name' => 'PostToolUse',
            'tool_input'      => ['file_path' => $file],
        ])));

        $this->artisan('job', [
            'name'         => 'lint_src',
            '--format'     => 'agent-hook',
            '--hook-input' => true,
            '--config'     => $this->configPath,
        ])->assertExitCode(0);

        $this->assertTheJobGotExactly($file);
    }

    /**
     * @test
     * @dataProvider namesTheShellWouldNotReadAsOneWord
     *
     * The names git reports for the staged files.
     */
    public function a_staged_file_reaches_the_tool_as_one_argument(string $name): void
    {
        $file = $this->fileNamed($name);
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([$file]);
        $fileUtils->setFilesThatShouldBeFoundInDirectories([$file]);
        $this->app->instance(FileUtilsInterface::class, $fileUtils);

        $this->artisan('flow', ['name' => 'lint', '--fast' => true, '--config' => $this->configPath])
            ->assertExitCode(1);

        $this->assertTheJobGotExactly($file);
    }

    /** @test Several files, each its own argument, in the order they were given. */
    public function every_file_of_the_run_is_its_own_argument(): void
    {
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);
        $files = [
            $this->fileNamed('con espacio.php'),
            $this->fileNamed('Ok.php'),
            $this->fileNamed('q$(touch {witness}).php'),
        ];
        $manifest = $this->root . '/changed.txt';
        file_put_contents($manifest, implode("\n", $files) . "\n");

        $this->artisan('job', ['name' => 'lint_src', '--files-from' => $manifest, '--config' => $this->configPath])
            ->assertExitCode(1);

        $this->assertSame($files, $this->jobArguments());
        $this->assertFileDoesNotExist(getcwd() . '/' . self::WITNESS);
    }
}
