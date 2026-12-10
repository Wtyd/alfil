<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\Platform;

/**
 * `alfil job <name> -- ARGS` hands ARGS to the tool. They were joined with
 * spaces and appended to the command as they came: the user's shell had
 * already consumed their quotes, so going through `sh` a second time any
 * metacharacter was read again. `-- --filter='A|B'` ran `… --filter=A|B` — a
 * pipe into a command called `B`.
 *
 * Invariant: the tool receives exactly the arguments typed after `--`, one
 * each and byte for byte, and the shell runs nothing else. An argument made
 * of plain characters leaves the generated command as it was.
 *
 * The witness job logs every argument it receives between brackets; the
 * witness file is what an executed argument would leave behind.
 *
 * Factor table: tests/System/Commands/factors-passthrough-arguments.md.
 */
class JobPassthroughArgumentsTest extends SystemTestCase
{
    private const WITNESS = 'alfil-passthrough-witness';

    private string $configPath;

    private string $logPath;

    /** @var string[] */
    private array $originalArgv = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (Platform::isWindows()) {
            $this->markTestSkipped('Runs its witness through /bin/sh.');
        }

        $root = getcwd() . '/' . self::TESTS_PATH;
        $this->configPath = $root . '/githooks.php';
        $this->logPath = $root . '/args.log';
        $this->originalArgv = $_SERVER['argv'] ?? [];

        @mkdir($root . '/src', 0777, true);
        file_put_contents(
            $root . '/args.sh',
            "for arg in \"\$@\"; do printf '[%s]\\n' \"\$arg\" >> $this->logPath; done\n"
        );
        $script = 'sh ' . self::TESTS_PATH . '/args.sh';
        $src = self::TESTS_PATH . '/src';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows([
                'options' => ['processes' => 1],
                'qa'      => ['jobs' => ['legacy']],
            ])
            ->setV3Jobs([
                // The four places a command is put together.
                'legacy'     => ['type' => 'custom', 'script' => $script],
                'structured' => ['type' => 'custom', 'script' => $script, 'paths' => [$src]],
                'generic'    => ['type' => 'phpcs', 'executable-path' => 'phpcs', 'paths' => [$src]],
                'md'         => ['type' => 'phpmd', 'executable-path' => 'phpmd', 'paths' => [$src], 'rules' => 'unusedcode'],
                'runner'     => ['type' => 'script', 'executable-path' => $script],
            ])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->originalArgv;
        @unlink(getcwd() . '/' . self::WITNESS);

        parent::tearDown();
    }

    /**
     * Run `job <name>` with the given command line as the process' own argv,
     * which is where the command reads what follows `--`.
     *
     * @param string[] $afterTheJobName everything typed after the job name
     * @return array<string, mixed> the JSON payload
     */
    private function runJob(string $job, array $afterTheJobName, bool $dryRun): array
    {
        $_SERVER['argv'] = array_merge(['alfil', 'job', $job], $afterTheJobName);
        $flags = $dryRun ? '--dry-run --format=json' : '--format=json';

        ob_start();
        $this->artisan("job $job $flags --config=$this->configPath")->run();
        $output = trim((string) ob_get_clean());

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, "Expected a JSON object on stdout, got:\n$output");

        return $decoded;
    }

    /**
     * @param string[] $arguments
     */
    private function witnessed(array $arguments): string
    {
        return implode('', array_map(static fn(string $argument): string => "[$argument]\n", $arguments));
    }

    /**
     * @test
     * @dataProvider argumentLists
     *
     * @param string[] $arguments
     */
    public function the_tool_receives_each_argument_as_it_was_typed(array $arguments): void
    {
        $arguments = str_replace('{witness}', self::WITNESS, $arguments);

        $payload = $this->runJob('legacy', array_merge(['--'], $arguments), false);

        $this->assertSame(0, $payload['jobs'][0]['exitCode'], $payload['jobs'][0]['output']);
        $this->assertSame($this->witnessed($arguments), (string) file_get_contents($this->logPath));
        $this->assertFileDoesNotExist(getcwd() . '/' . self::WITNESS, 'An argument was executed by the shell.');
    }

    /** @return array<string, array{0: string[]}> */
    public function argumentLists(): array
    {
        return [
            'one plain argument (control)'      => [['--filter=testFoo']],
            'several plain arguments'           => [['--filter=testFoo', '--memory-limit=2G', '-v']],
            'pipe'                              => [['--filter=OutputFormatsTest|FlowResultRendererTest']],
            'semicolon'                         => [['a;touch {witness};b']],
            'ampersand'                         => [['a&touch {witness}&b']],
            'command substitution'              => [['--x=$(touch {witness})']],
            'backticks'                         => [['--x=`touch {witness}`']],
            'variable'                          => [['--home=$HOME']],
            'glob'                              => [['*', 'src/*.php']],
            'redirection'                       => [['a>{witness}']],
            'parentheses'                       => [['--filter=(A|B)::test']],
            'a space inside'                    => [['--testdox-text=my report.txt']],
            'single quote inside'               => [["--filter=it's"]],
            'double quote inside'               => [['--filter=say "hi"']],
            'quote, then a substitution'        => [["a'\$(touch {witness})'b"]],
            'empty argument'                    => [['--first', '', '--last']],
            'backslash'                         => [['--filter=App\\\\Tests\\\\Unit']],
            'a second separator'                => [['--', '--filter=x']],
            'looks like an option of alfil'     => [['--config=/nowhere.php', '--dry-run']],
            'everything at once'                => [["a b'c\"d\$(touch {witness})`e`;f&g|h>i*j", 'plain', '']],
        ];
    }

    /**
     * @test An argument made of plain characters leaves the command as it
     *       always was: nothing is quoted that does not need it.
     */
    public function plain_arguments_leave_the_generated_command_unchanged(): void
    {
        $payload = $this->runJob('legacy', ['--', '--filter=testFoo', '--memory-limit=2G'], true);

        $this->assertSame(
            'sh ' . self::TESTS_PATH . '/args.sh --filter=testFoo --memory-limit=2G',
            $payload['jobs'][0]['command']
        );
    }

    /**
     * @test
     * @dataProvider commandLinesWithoutArguments
     *
     * @param string[] $afterTheJobName
     */
    public function nothing_is_appended_when_there_are_no_arguments(array $afterTheJobName): void
    {
        $payload = $this->runJob('legacy', $afterTheJobName, true);

        $this->assertSame('sh ' . self::TESTS_PATH . '/args.sh', $payload['jobs'][0]['command']);
    }

    /** @return array<string, array{0: string[]}> */
    public function commandLinesWithoutArguments(): array
    {
        return [
            'no separator'                  => [[]],
            'a separator and nothing after' => [['--']],
        ];
    }

    /**
     * @test
     * @dataProvider jobKinds
     *
     * The arguments are appended in four places — the generic builder, the
     * custom job (with and without `paths`), the script job and phpmd.
     */
    public function every_kind_of_job_gets_the_arguments_quoted(string $job, string $expectedCommand): void
    {
        $payload = $this->runJob($job, ['--', '--filter=A|B', 'two words', 'plain'], true);

        $this->assertSame($expectedCommand, $payload['jobs'][0]['command']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function jobKinds(): array
    {
        $script = 'sh ' . self::TESTS_PATH . '/args.sh';
        $src = self::TESTS_PATH . '/src';
        $extra = "'--filter=A|B' 'two words' plain";

        return [
            'custom, the script is the command' => ['legacy', "$script $extra"],
            'custom with paths'                 => ['structured', "$script $src $extra"],
            'generic (phpcs)'                   => ['generic', "phpcs --parallel=1 $extra $src"],
            'phpmd'                             => ['md', "phpmd $src ansi unusedcode $extra"],
            'script'                            => ['runner', "$script $extra"],
        ];
    }
}
