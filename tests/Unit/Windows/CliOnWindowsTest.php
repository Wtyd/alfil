<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

use Symfony\Component\Process\Process;
use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;

/**
 * The commands, run as a user runs them: the real `alfil` in a process of its
 * own, inside a project of the temp directory. It is the only cover of
 * `app/Commands` on Windows, where the system suite does not run.
 *
 * The jobs are one PHP script, the witness: it logs the arguments it gets,
 * writes to both output channels and ends with the code it is told.
 *
 * Factor table: factors-windows.md, section F.
 *
 * @requires OS WIN
 */
class CliOnWindowsTest extends UnitTestCase
{
    use WindowsSandbox;

    private const WITNESS = <<<'PHP'
<?php
$exit = 0;
$arguments = [];
foreach (array_slice($argv, 1) as $argument) {
    if (strpos($argument, '--exit=') === 0) {
        $exit = (int) substr($argument, 7);
        continue;
    }
    $arguments[] = $argument;
}
file_put_contents(
    dirname(__DIR__) . '/job-args.log',
    json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
    FILE_APPEND
);
fwrite(STDOUT, "out-marker\n");
fwrite(STDERR, "err-marker\n");
exit($exit);
PHP;

    /** The checkout of Alfil under test. */
    private string $alfil;

    private string $project;

    protected function setUp(): void
    {
        $this->alfil = (string) getcwd();
        $this->project = $this->makeSandbox('alfil-cli');
        $lint = ['paths' => ['src'], 'accelerable' => true];
        $this->write('alfil.php', (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3GlobalOptions(['processes' => 2])
            ->addV3Flow('qa', ['ok', 'ko'])
            ->addV3Job('ok', 'custom', ['script' => 'php tools/witness.php --exit=0'])
            ->addV3Job('ko', 'custom', ['script' => 'php tools/witness.php --exit=2'])
            ->addV3Job('lint', 'custom', ['script' => 'php tools/witness.php --exit=0'] + $lint)
            ->addV3Job('lint_ko', 'custom', ['script' => 'php tools/witness.php --exit=1'] + $lint)
            ->buildPhp());
        $this->write('tools/witness.php', self::WITNESS);
        foreach (['Foo.php', 'Bar.php', 'my file.php', '100%.php', 'hey!.php', 'a&b.php'] as $file) {
            $this->write("src/$file", '<?php');
        }
        mkdir($this->project . DIRECTORY_SEPARATOR . 'reports');
    }

    protected function tearDown(): void
    {
        $this->removeSandbox();
    }

    /** `{project}` is the project with `\`, `{project/}` with `/`. */
    private function spell(string $template): string
    {
        return strtr($template, [
            '{project}'  => $this->project,
            '{project/}' => str_replace('\\', '/', $this->project),
        ]);
    }

    /** @test */
    public function a_flow_reports_each_job_with_its_exit_code_and_output(): void
    {
        $run = $this->alfil(['flow', 'qa', '--format=json']);

        $payload = $this->json($run);
        $this->assertSame(1, $run->getExitCode());
        $this->assertSame([false, 1, 1], [$payload['success'], $payload['passed'], $payload['failed']]);
        $jobs = array_column($payload['jobs'], null, 'name');
        $this->assertSame([0, true], [$jobs['ok']['exitCode'], $jobs['ok']['success']]);
        $this->assertSame([2, false], [$jobs['ko']['exitCode'], $jobs['ko']['success']]);
        $this->assertStringContainsString('out-marker', $jobs['ko']['output']);
        $this->assertStringContainsString('err-marker', $jobs['ko']['output']);
    }

    /**
     * @test
     * @dataProvider configSpellings
     */
    public function the_configuration_is_found_however_config_names_it(string $config): void
    {
        $run = $this->alfil(['job', 'ok', '--format=json', '--config=' . $this->spell($config)]);

        $payload = $this->json($run);
        $this->assertSame(0, $run->getExitCode());
        $this->assertSame([true, 'ok'], [$payload['success'], $payload['jobs'][0]['name']]);
    }

    /** @return array<string, array{0: string}> */
    public function configSpellings(): array
    {
        return [
            'relative'              => ['alfil.php'],
            'relative, with a dot'  => ['.\\alfil.php'],
            'absolute, backslashes' => ['{project}\\alfil.php'],
            'absolute, slashes'     => ['{project/}/alfil.php'],
        ];
    }

    /**
     * @test
     * @dataProvider filesOnTheCommandLine
     *
     * `--files` as a Windows user types it. The job gets each file as one
     * argument, written with `/`.
     *
     * @param string[] $received
     */
    public function the_files_of_the_command_line_reach_the_job(string $files, array $received): void
    {
        $run = $this->alfil(['job', 'lint', '--format=json', '--files=' . $this->spell($files)]);

        $this->assertSame(0, $run->getExitCode(), $run->getOutput() . $run->getErrorOutput());
        $this->assertSame([array_map([$this, 'spell'], $received)], $this->jobArguments());
    }

    /** @return array<string, array{0: string, 1: string[]}> */
    public function filesOnTheCommandLine(): array
    {
        return [
            'relative, backslashes' => ['src\\Foo.php', ['src/Foo.php']],
            'relative, slashes'     => ['src/Foo.php', ['src/Foo.php']],
            'absolute, backslashes' => ['{project}\\src\\Foo.php', ['{project/}/src/Foo.php']],
            'two files'             => ['src\\Foo.php,src\\Bar.php', ['src/Foo.php', 'src/Bar.php']],
            'a space in the name'   => ['src\\my file.php', ['src/my file.php']],
            'a percent in the name' => ['src\\100%.php', ['src/100%.php']],
            'an exclamation'        => ['src\\hey!.php', ['src/hey!.php']],
            'an ampersand'          => ['src\\a&b.php', ['src/a&b.php']],
        ];
    }

    /**
     * @test
     * @dataProvider textRuns
     *
     * The log of a failing job is what a person reads first. On the Windows
     * runner the log of `alfil job` came without it.
     *
     * @param string[] $command
     * @param array<string, string|false> $environment
     */
    public function the_text_output_shows_what_a_failing_job_printed(array $command, array $environment): void
    {
        $run = $this->alfil($command, $environment);

        $this->assertSame(1, $run->getExitCode());
        $this->assertStringContainsString('out-marker', $run->getOutput(), "stderr was:\n" . $run->getErrorOutput());
        $this->assertStringContainsString('err-marker', $run->getOutput() . $run->getErrorOutput());
        $this->assertStringContainsString('ko - KO', $run->getOutput());
    }

    /** @return array<string, array{0: string[], 1: array<string, string|false>}> */
    public function textRuns(): array
    {
        $onCi = ['GITHUB_ACTIONS' => 'true'];

        return [
            'job'                   => [['job', 'ko'], []],
            'job, on CI'            => [['job', 'ko'], $onCi],
            'job, on CI, progress'  => [['job', 'ko', '--show-progress'], $onCi],
            'flow, sequential'      => [['flow', 'qa', '--processes=1'], []],
            'flow, parallel'        => [['flow', 'qa'], []],
            'flow, parallel, on CI' => [['flow', 'qa'], $onCi],
        ];
    }

    /**
     * @test
     * `--fast-dirty` asks git for the files; their names come back through
     * cmd.exe twice, once from git and once to the job.
     */
    public function fast_dirty_gives_the_job_the_files_of_the_working_tree(): void
    {
        $git = 'git -C "' . $this->project . '" -c user.name=test -c user.email=test@example.com ';
        shell_exec($git . 'init --quiet 2>&1');
        shell_exec($git . 'add . 2>&1');
        shell_exec($git . 'commit --quiet --no-verify -m first 2>&1');
        $this->write('src/Foo.php', '<?php // changed');
        $this->write('src/new file.php', '<?php');
        $this->write('src/50%.php', '<?php');

        $run = $this->alfil(['job', 'lint', '--format=json', '--fast-dirty']);

        $this->assertSame(0, $run->getExitCode(), $run->getOutput() . $run->getErrorOutput());
        $received = $this->jobArguments();
        $this->assertCount(1, $received);
        sort($received[0]);
        $this->assertSame(['src/50%.php', 'src/Foo.php', 'src/new file.php'], $received[0]);
    }

    /** @test */
    public function the_payload_goes_to_the_file_output_names(): void
    {
        $run = $this->alfil(['flow', 'qa', '--format=json', '--output=reports\\result.json']);

        $this->assertSame(1, $run->getExitCode());
        $written = json_decode((string) file_get_contents($this->project . '\\reports\\result.json'), true);
        $this->assertSame(['qa', false], [$written['flow'], $written['success']]);
    }

    /**
     * @test
     * Every job of the fixture runs `php`, which only the PATH can resolve:
     * the check that used to call each of them missing.
     */
    public function conf_check_finds_the_executables_of_the_jobs(): void
    {
        $run = $this->alfil(['conf:check', '--format=json']);

        $payload = $this->json($run);
        $this->assertSame(0, $run->getExitCode());
        $this->assertSame([true, []], [$payload['valid'], $payload['errors']]);
        $this->assertSame(
            ['ok' => [], 'ko' => [], 'lint' => [], 'lint_ko' => []],
            array_column($payload['jobs'], 'issues', 'name')
        );
    }

    /** @test */
    public function system_info_gives_the_cpus_and_no_memory_figure(): void
    {
        $run = $this->alfil(['system:info', '--format=json']);

        $payload = $this->json($run);
        $this->assertSame(0, $run->getExitCode());
        $this->assertSame((int) getenv('NUMBER_OF_PROCESSORS'), $payload['cpus']);
        $this->assertSame([null, null], [$payload['memory']['totalMb'], $payload['memory']['availableMb']]);
    }

    /** @test */
    public function installed_hooks_are_reported_as_ready_to_run(): void
    {
        shell_exec('git -C "' . $this->project . '" init --quiet 2>&1');

        $install = $this->alfil(['hook']);
        $status = $this->alfil(['status', '--format=json']);

        $this->assertSame(0, $install->getExitCode(), $install->getOutput() . $install->getErrorOutput());
        $this->assertFileExists($this->project . '\\.alfil\\hooks\\pre-commit');
        $payload = $this->json($status);
        $this->assertSame(
            ['configured' => true, 'value' => '.alfil/hooks', 'directory' => '.alfil/hooks', 'legacy' => false],
            $payload['hooksPath']
        );
        $this->assertSame(
            [['event' => 'pre-commit', 'status' => 'synced', 'executable' => true, 'targets' => ['qa'], 'callsRemovedBinary' => false]],
            $payload['events']
        );
    }

    /**
     * @test
     * @dataProvider editedFiles
     *
     * An agent names the file it edited the way Windows names it, inside the
     * JSON it writes to stdin.
     *
     * @param string[][] $received
     */
    public function the_file_of_a_hook_event_is_the_one_the_job_checks(string $file, bool $blocks, array $received): void
    {
        $event = (string) json_encode(['hook_event_name' => 'PostToolUse', 'tool_input' => ['file_path' => $this->spell($file)]]);

        $run = $this->alfil(['job', 'lint_ko', '--format=agent-hook', '--hook-input'], [], $event);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $answer = json_decode($run->getOutput(), true);
        $this->assertSame($blocks ? 'block' : null, $answer['decision'] ?? null, $run->getOutput());
        $expected = [];
        foreach ($received as $arguments) {
            $expected[] = array_map([$this, 'spell'], $arguments);
        }
        $this->assertSame($expected, $this->jobArguments());
    }

    /** @return array<string, array{0: string, 1: bool, 2: string[][]}> */
    public function editedFiles(): array
    {
        return [
            'under the job paths, backslashes' => ['{project}\\src\\Foo.php', true, [['{project/}/src/Foo.php']]],
            'under the job paths, slashes'     => ['{project/}/src/Foo.php', true, [['{project/}/src/Foo.php']]],
            'a space in the name'              => ['{project}\\src\\my file.php', true, [['{project/}/src/my file.php']]],
            'outside the job paths'            => ['{project}\\tools\\witness.php', false, []],
            'not on disk'                      => ['{project}\\src\\Missing.php', false, []],
        ];
    }

    /**
     * @param string[] $arguments
     * @param array<string, string|false> $environment
     */
    private function alfil(array $arguments, array $environment = [], ?string $stdin = null): Process
    {
        $process = new Process(
            array_merge([PHP_BINARY, $this->alfil . DIRECTORY_SEPARATOR . 'alfil'], $arguments),
            $this->project,
            // Off CI unless the test says otherwise: the runner itself is one.
            $environment + ['GITHUB_ACTIONS' => false, 'CI' => false, 'XDEBUG_MODE' => 'off']
        );
        $process->setTimeout(120);
        if ($stdin !== null) {
            $process->setInput($stdin);
        }
        $process->run();

        return $process;
    }

    /** @return array<string, mixed> */
    private function json(Process $run): array
    {
        $payload = json_decode($run->getOutput(), true);
        $this->assertIsArray($payload, "stdout:\n" . $run->getOutput() . "\nstderr:\n" . $run->getErrorOutput());

        return $payload;
    }

    /** @return string[][] the arguments of each run of the witness, in order */
    private function jobArguments(): array
    {
        $log = $this->project . DIRECTORY_SEPARATOR . 'job-args.log';
        if (!is_file($log)) {
            return [];
        }

        return array_map(
            static function (string $line): array {
                return (array) json_decode($line, true);
            },
            explode("\n", trim((string) file_get_contents($log)))
        );
    }
}
