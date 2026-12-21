<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationChecker;
use Wtyd\Alfil\Utils\Platform;
use Wtyd\Alfil\Utils\ShellArgument;

/**
 * What Alfil writes into a command line, read by the real cmd.exe.
 *
 * Factor table: factors-windows.md, section A.
 *
 * @requires OS WIN
 */
class ShellOnWindowsTest extends UnitTestCase
{
    use WindowsSandbox;

    protected function setUp(): void
    {
        $this->makeSandbox('alfil-shell');
    }

    protected function tearDown(): void
    {
        $this->removeSandbox();
    }

    /**
     * @test
     * @dataProvider namesAndRunners
     *
     * I1. The name of a file reaches the tool as one argument, and as the same
     * name, however the command is run: by the executor of the jobs (Symfony
     * Process) or by a plain exec(), as the git commands are.
     */
    public function a_file_name_reaches_the_tool_as_one_argument(string $name, string $runner): void
    {
        $echo = $this->write('args.php', '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);');
        $command = 'php "' . $echo . '" ' . ShellArgument::quote($name);

        if ($runner === 'process') {
            $process = Process::fromShellCommandLine($command);
            $process->run();
            $printed = $process->getOutput();
        } else {
            $printed = (string) shell_exec($command);
        }

        $this->assertSame([$name], json_decode($printed, true), "The command was: $command\nIt printed: $printed");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function namesAndRunners(): array
    {
        $names = [
            'plain'           => 'src/Foo.php',
            'backslashes'     => 'src\\Sub\\Foo.php',
            'drive'           => 'C:\\project\\src\\Foo.php',
            'space'           => 'src/my file.php',
            'ampersand'       => 'src/a&b.php',
            'parentheses'     => 'src/copy (1).php',
            'caret'           => 'src/a^b.php',
            'single quote'    => "src/it's.php",
            'semicolon'       => 'src/a;b.php',
            'comma and equals' => 'src/a,b=c.php',
            'non ASCII'       => 'src/año.php',
            'percent'         => 'src/100%.php',
            'a variable name' => 'src/%PATH%.php',
            'exclamation'     => 'src/hey!.php',
        ];

        $cases = [];
        foreach ($names as $label => $name) {
            foreach (['process', 'exec'] as $runner) {
                $cases["$label · $runner"] = [$name, $runner];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider plainNames
     *
     * A name cmd.exe reads as it is stays as it is: the command of a job
     * reads as the user wrote it.
     */
    public function a_plain_name_is_not_quoted(string $name): void
    {
        $this->assertSame($name, ShellArgument::quote($name));
    }

    /** @return array<string, array{0: string}> */
    public function plainNames(): array
    {
        return [
            'relative'    => ['src/Foo.php'],
            'backslashes' => ['src\\Sub\\Foo.php'],
            'drive'       => ['C:\\project\\src\\Foo.php'],
        ];
    }

    /**
     * @test
     * @dataProvider namesThatNeedQuotes
     */
    public function a_name_cmd_would_read_otherwise_is_quoted(string $name): void
    {
        $this->assertNotSame($name, ShellArgument::quote($name));
    }

    /** @return array<string, array{0: string}> */
    public function namesThatNeedQuotes(): array
    {
        return [
            'space'       => ['src/my file.php'],
            'ampersand'   => ['src/a&b.php'],
            'percent'     => ['src/100%.php'],
            'exclamation' => ['src/hey!.php'],
            'caret'       => ['src/a^b.php'],
            'parentheses' => ['src/copy (1).php'],
        ];
    }

    /**
     * @test
     * The redirection Alfil appends to the commands it wants quiet silences
     * stderr and leaves the command, its stdout and its exit code alone.
     */
    public function the_stderr_redirection_silences_only_stderr(): void
    {
        $noisy = 'php "' . $this->write('noisy.php', '<?php fwrite(STDERR, "noise"); echo "kept"; exit(4);') . '"';

        $loud = Process::fromShellCommandLine($noisy);
        $loud->run();
        $quiet = Process::fromShellCommandLine($noisy . ' ' . Platform::stderrRedirect());
        $quiet->run();

        $this->assertSame(['kept', 'noise', 4], [$loud->getOutput(), $loud->getErrorOutput(), $loud->getExitCode()]);
        $this->assertSame(['kept', '', 4], [$quiet->getOutput(), $quiet->getErrorOutput(), $quiet->getExitCode()]);
    }

    /**
     * @test
     * Why the redirection is not written by hand: the POSIX spelling makes
     * cmd.exe refuse the whole command, which is how `conf:check` came to
     * report every executable as missing.
     */
    public function the_posix_redirection_breaks_the_command(): void
    {
        $fine = 'php "' . $this->write('fine.php', '<?php echo "kept";') . '"';

        $process = Process::fromShellCommandLine($fine . ' 2>/dev/null');
        $process->run();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
    }

    /**
     * @test
     * @dataProvider executables
     */
    public function an_executable_is_found_the_way_windows_finds_it(string $executable, bool $exists): void
    {
        $executable = str_replace('{file}', $this->write('tools/my-tool.bat', "@echo off\r\n"), $executable);
        $checker = new ConfigurationChecker();

        $this->assertSame($exists, $checker->executableExists($executable));
        $this->assertSame($exists ? null : "executable '$executable' not found", $checker->validateExecutable($executable));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public function executables(): array
    {
        return [
            'in the PATH, no extension'      => ['php', true],
            'in the PATH, with extension'    => ['php.exe', true],
            'in the PATH, another case'      => ['PHP', true],
            'part of Windows'                => ['cmd', true],
            'a command line'                 => ['php -v', true],
            'a file, by its path'            => ['{file}', true],
            'a file, followed by arguments'  => ['{file} --flag', true],
            'not installed'                  => ['alfil-no-such-tool', false],
            'not installed, with arguments'  => ['alfil-no-such-tool --flag', false],
        ];
    }
}
