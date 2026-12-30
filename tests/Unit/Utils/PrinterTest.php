<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Wtyd\Alfil\Utils\Printer;

/**
 * The Printer colours only where the colours render: when told to, on a CI
 * runner (whose logs render ANSI, as FlowResultRenderer assumes when it forces
 * the Symfony output there) or when stdout is a terminal. Through a pipe the
 * text is plain.
 *
 * Decision table over (explicit flag, CI, stdout is a TTY):
 *
 * | flag  | CI  | TTY | colours |
 * |-------|-----|-----|---------|
 * | true  | *   | *   | yes     |
 * | false | *   | *   | no      |
 * | null  | yes | *   | yes     |
 * | null  | no  | yes | yes     |
 * | null  | no  | no  | no      |
 *
 * Neither the TTY row nor the pipe row can be pinned under PHPUnit, whose
 * stdout may or may not be a terminal: each one is pinned in a child process
 * here, and the pipe row on the real binary too, by
 * OutputFormatsReleaseTest::text_output_through_a_pipe_carries_no_ansi_escapes.
 */
class PrinterTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (['GITHUB_ACTIONS', 'GITLAB_CI'] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    private function capture(callable $print): string
    {
        ob_start();
        $print();

        return (string) ob_get_clean();
    }

    /**
     * @test
     * @dataProvider lines
     *
     * @param mixed[] $args
     */
    public function a_decorated_printer_colours_the_message_and_leaves_the_markers_outside(
        string $method,
        array $args,
        string $coloured
    ): void {
        $printer = new Printer(true);

        $this->assertSame($coloured, $this->capture(function () use ($printer, $method, $args): void {
            $printer->$method(...$args);
        }));
    }

    /**
     * @test
     * @dataProvider lines
     *
     * @param mixed[] $args
     */
    public function a_plain_printer_writes_the_same_text_without_escapes(
        string $method,
        array $args,
        string $coloured,
        string $plain
    ): void {
        $printer = new Printer(false);

        $this->assertSame($plain, $this->capture(function () use ($printer, $method, $args): void {
            $printer->$method(...$args);
        }));
    }

    /** @return array<string, array{string, mixed[], string, string}> */
    public function lines(): array
    {
        return [
            'success: green block'      => ['success', ['done'], "\e[42m\e[30mdone\e[0m\n", "done\n"],
            'info is success'           => ['info', ['done'], "\e[42m\e[30mdone\e[0m\n", "done\n"],
            'error: red block'          => ['error', ['bad'], "\e[41m\e[30mbad\e[0m\n", "bad\n"],
            'warning: yellow block'     => ['warning', ['hmm'], "\e[43m\e[30mhmm\e[0m\n", "hmm\n"],
            'comment is warning'        => ['comment', ['hmm'], "\e[43m\e[30mhmm\e[0m\n", "hmm\n"],
            'resultError: marker outside the block' => [
                'resultError', ['bad'], "❌ \e[41m\e[30mbad\e[0m\n", "❌ bad\n",
            ],
            'resultWarning: marker outside the block' => [
                'resultWarning', ['hmm'], "⚠️ \e[43m\e[30mhmm\e[0m\n", "⚠️ hmm\n",
            ],
            'jobSuccess: indentation outside, padding inside' => [
                'jobSuccess', ['lint', '1s'], "  \e[42m\e[30m lint - OK. Time: 1s \e[0m\n", "   lint - OK. Time: 1s \n",
            ],
            'jobError: indentation outside, padding inside' => [
                'jobError', ['lint', '1s'], "  \e[41m\e[30m lint - KO. Time: 1s \e[0m\n", "   lint - KO. Time: 1s \n",
            ],
            'line: never coloured'      => ['line', ['raw'], "raw\n", "raw\n"],
        ];
    }

    /** @test */
    public function paint_wraps_the_text_in_the_given_codes_only_when_decorated(): void
    {
        $this->assertSame("\e[36mlint\e[0m", (new Printer(true))->paint('lint', '36'));
        $this->assertSame("\e[42m\e[30mlint\e[0m", (new Printer(true))->paint('lint', '42', '30'));
        $this->assertSame('lint', (new Printer(false))->paint('lint', '36'));
    }

    /**
     * @test
     * @dataProvider ciEnvironments
     *
     * Rows 3 of the table: on a CI runner the colours render in the logs, so
     * the auto-detected printer colours whatever stdout is.
     */
    public function on_a_ci_runner_the_default_printer_colours(string $variable, string $value): void
    {
        putenv("$variable=$value");

        $this->assertSame("\e[41m\e[30mbad\e[0m", (new Printer())->paint('bad', '41', '30'));
    }

    /**
     * @test
     * Row 5 of the table, pinned in a child process whose stdout is a pipe —
     * never a terminal, whoever runs the suite. In-process the answer would
     * depend on how PHPUnit was launched.
     */
    public function off_ci_and_through_a_pipe_the_default_printer_writes_plain_text(): void
    {
        $env = getenv();
        unset($env['GITHUB_ACTIONS'], $env['GITLAB_CI']);
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' echo (new \Wtyd\Alfil\Utils\Printer())->paint("lint", "36");';

        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertSame('lint', $stdout);
    }

    /**
     * @test
     * Row 4 of the table, pinned in a child process whose stdout is a
     * pseudoterminal, whoever runs the suite. Where there are none to open,
     * Windows among them, the row is left to the test below.
     */
    public function off_ci_and_on_a_terminal_the_default_printer_colours(): void
    {
        if (!Process::isPtySupported()) {
            $this->markTestSkipped('this system cannot open a pseudoterminal');
        }
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' echo (new \Wtyd\Alfil\Utils\Printer())->paint("lint", "36");';

        $process = new Process([PHP_BINARY, '-r', $script], null, ['GITHUB_ACTIONS' => false, 'GITLAB_CI' => false]);
        $process->setPty(true);
        $process->run();

        $this->assertSame("\e[36mlint\e[0m", $process->getOutput());
    }

    /**
     * @test
     * Rows 4 and 5 seen from inside the suite: off CI the default printer
     * colours exactly when stdout is a terminal. Which of the two rows a run
     * exercises depends on how PHPUnit was launched. The child processes above
     * pin each row whatever that is, but mutation testing does not reach
     * the code a child process loads, and this test is the one it sees.
     */
    public function off_ci_the_default_printer_colours_only_on_a_terminal(): void
    {
        $expected = stream_isatty(STDOUT) ? "\e[36mlint\e[0m" : 'lint';

        $this->assertSame($expected, (new Printer())->paint('lint', '36'));
    }

    /**
     * @test
     * @dataProvider framedErrorBlockCases
     *
     * The error block is framed by two 80-wide rules. Output up to 20 + 3 lines
     * is shown whole; longer output keeps the first 20 and the last 3 lines
     * around a marker that counts the lines left out.
     *
     * @param string[] $expectedBody the lines inside the frame, without the `  │ ` prefix
     */
    public function framed_error_block_shows_head_and_tail_of_long_output(int $lineCount, array $expectedBody): void
    {
        $printed = $this->capture(function () use ($lineCount): void {
            (new Printer(false))->framedErrorBlock('phpstan', implode("\n", self::numberedLines(1, $lineCount)));
        });

        $rows = explode("\n", $printed);
        $this->assertSame('', array_pop($rows), 'the block ends with a newline');
        $this->assertSame('  ┌' . str_repeat('─', 79), array_shift($rows));
        $this->assertSame('  └' . str_repeat('─', 79), array_pop($rows));
        $this->assertSame(array_map(static function (string $line): string {
            return "  │ $line";
        }, $expectedBody), $rows);
    }

    /** @return array<string, array{int, string[]}> */
    public function framedErrorBlockCases(): array
    {
        return [
            'one line: shown whole' => [1, ['l1']],
            'at the limit of 23: shown whole' => [23, self::numberedLines(1, 23)],
            'one over the limit: a single line left out' => [
                24,
                array_merge(self::numberedLines(1, 20), [self::omittedMarker(1)], self::numberedLines(22, 24)),
            ],
            'well over the limit: first 20 and last 3' => [
                30,
                array_merge(self::numberedLines(1, 20), [self::omittedMarker(7)], self::numberedLines(28, 30)),
            ],
        ];
    }

    /** @return string[] 'l1', 'l2', … */
    private static function numberedLines(int $from, int $to): array
    {
        return array_map(static function (int $n): string {
            return "l$n";
        }, range($from, $to));
    }

    private static function omittedMarker(int $omitted): string
    {
        return "... ($omitted lines omitted — run 'alfil job phpstan' for full output)";
    }

    /** @return array<string, array{string, string}> */
    public function ciEnvironments(): array
    {
        return [
            'GitHub Actions' => ['GITHUB_ACTIONS', 'true'],
            'GitLab CI'      => ['GITLAB_CI', 'true'],
        ];
    }
}
