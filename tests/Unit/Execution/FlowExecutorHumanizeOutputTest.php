<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\OutputHandlerSpy;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Jobs\JobAbstract;
use Wtyd\Alfil\Jobs\PhpCsFixerJob;
use Wtyd\Alfil\Jobs\PhpstanJob;

/**
 * BUG-18: covers the decision table of the humanisation step in
 * `FlowExecutor::buildResult`.
 *
 * Factors:
 *   - structuredFormat: true / false
 *   - Parser registered for the job type: yes (phpstan, …) / no (local-script)
 *
 * Invariants under test for every row:
 *   - `JobResult.output` is ALWAYS the raw process output (never humanised).
 *     The file-based formatters (JsonResultFormatter / JunitResultFormatter /
 *     SarifResultFormatter / CodeClimateResultFormatter) all consume that
 *     field and must keep getting the JSON they parse.
 *   - The OutputHandler sees the humanised version ONLY when both
 *     structuredFormat = true AND a parser is registered for the job type;
 *     otherwise it sees the raw output (unchanged from pre-BUG-18 behaviour).
 *
 * That was the handler that waits for the end. The one that prints on the way
 * (one process, `alfil job`) has its own table in consoleCases(), with three
 * factors more: what the tool leaves on stdout, whether it says something on
 * stderr, and how the job ends.
 *
 * Not on Windows: its jobs are POSIX shell scripts.
 *
 * @requires OS Linux|Darwin
 */
class FlowExecutorHumanizeOutputTest extends UnitTestCase
{
    /**
     * Row A — structuredFormat=true, parser registered.
     * onJobError receives the human listing; JobResult.output stays JSON.
     *
     * @test
     */
    public function row_a_structured_with_parser_humanises_for_handler_but_keeps_raw_in_jobresult(): void
    {
        $rawJson = '{"totals":{"errors":1},"files":{"src/Foo.php":'
            . '{"errors":1,"messages":[{"message":"Class Foo not found.","line":42,'
            . '"identifier":"class.notFound"}]}}}';

        $job = $this->phpstanJobEmitting($rawJson);

        $spy = new OutputHandlerSpy();
        $executor = new FlowExecutor($spy);
        $executor->setStructuredFormat(true);

        $result = $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration(false, 1)));

        $this->assertCount(1, $spy->errorJobs);
        $handlerOutput = $spy->errorJobs[0]['output'];

        // Humanised content reached the handler.
        $this->assertStringContainsString('src/Foo.php', $handlerOutput);
        $this->assertStringContainsString('line 42', $handlerOutput);
        $this->assertStringContainsString('[class.notFound]', $handlerOutput);
        $this->assertStringNotContainsString('"totals":', $handlerOutput);

        // JobResult preserves the raw JSON for file-based formatters.
        $jobResult = $result->getJobResults()[0];
        $this->assertStringContainsString('"totals":', $jobResult->getOutput());
        $this->assertStringContainsString('"files":', $jobResult->getOutput());
    }

    /**
     * Row B — structuredFormat=true, NO parser for jobType (local-script).
     * Falls back to the raw output for both the handler and the JobResult.
     *
     * @test
     */
    public function row_b_structured_without_parser_falls_back_to_raw_on_both_paths(): void
    {
        $raw = "custom failure: missing config\nexpected file not found";
        $job = $this->localScriptJobEmitting($raw);

        $spy = new OutputHandlerSpy();
        $executor = new FlowExecutor($spy);
        $executor->setStructuredFormat(true);

        $result = $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration(false, 1)));

        $this->assertCount(1, $spy->errorJobs);
        $this->assertStringContainsString('custom failure', $spy->errorJobs[0]['output']);
        $this->assertStringContainsString('custom failure', $result->getJobResults()[0]->getOutput());
    }

    /**
     * Row C — structuredFormat=false, parser registered.
     * No humanisation; the handler sees the raw output exactly as the JobResult does.
     *
     * @test
     */
    public function row_c_unstructured_with_parser_does_not_humanise(): void
    {
        // With structuredFormat=false the tool would emit its native human
        // output, not JSON. Simulate that — and confirm the executor does
        // not invoke the formatter (which would otherwise fall back to raw
        // anyway, but we want to guarantee the structuredFormat guard short-
        // circuits BEFORE invoking the formatter).
        $raw = " ------ ------- \n  Line   src/Foo.php\n  42     Class Foo not found.\n";
        $job = $this->phpstanJobEmitting($raw);

        $spy = new OutputHandlerSpy();
        $executor = new FlowExecutor($spy);
        // structuredFormat stays at its default (false).

        $result = $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration(false, 1)));

        $this->assertCount(1, $spy->errorJobs);
        $this->assertSame(
            $result->getJobResults()[0]->getOutput(),
            $spy->errorJobs[0]['output'],
            'When structuredFormat is off the handler must receive the raw output unchanged'
        );
        $this->assertStringContainsString('Class Foo not found.', $spy->errorJobs[0]['output']);
    }

    /**
     * Row D — structuredFormat=false, no parser for jobType.
     * Same as C: raw on both paths.
     *
     * @test
     */
    public function row_d_unstructured_without_parser_does_not_humanise(): void
    {
        $raw = "plain failure message\n";
        $job = $this->localScriptJobEmitting($raw);

        $spy = new OutputHandlerSpy();
        $executor = new FlowExecutor($spy);

        $result = $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration(false, 1)));

        $this->assertCount(1, $spy->errorJobs);
        $this->assertSame(
            $result->getJobResults()[0]->getOutput(),
            $spy->errorJobs[0]['output']
        );
        $this->assertStringContainsString('plain failure message', $spy->errorJobs[0]['output']);
    }

    /** @return array<string, array<int, mixed>> */
    public function consoleCases(): array
    {
        $json = '{"files":{"src/Foo.php":{"messages":[{"message":"Class Foo not found.","line":42,"identifier":"class.notFound"}]}}}';
        $listing = "src/Foo.php\n  line 42  Class Foo not found.  [class.notFound]\n\nTotals: 1 file, 1 issue\n";
        $cutShort = '{"files":{"src/Foo.php":';
        $fixer = '[{"check_name":"PHP-CS-Fixer.array_syntax","description":"Short arrays.","location":{"path":"src/Foo.php","lines":{"begin":3,"end":3}}}]';
        $fixerListing = "src/Foo.php\n  line 3  Short arrays.  [array_syntax]\n\nTotals: 1 file, 1 issue\n";

        // job config, stdout, stderr, exit code, printed from stdout, body of the error (null: the job is OK)
        return [
            'JSON with issues'                             => [['type' => 'phpstan'], $json, '', 1, $listing, $listing],
            'JSON with issues, and something on stderr'    => [['type' => 'phpstan'], $json, "Note\n", 1, $listing, $listing],
            'a parser that admits nothing but the JSON'    => [['type' => 'php-cs-fixer', 'dry-run' => true], $fixer, "Note\n", 8, $fixerListing, $fixerListing],
            'JSON cut short, the reason on stderr'         => [['type' => 'phpstan'], $cutShort, "Fatal\n", 255, $cutShort, "{$cutShort}Fatal\n"],
            'blank stdout, the reason on stderr'           => [['type' => 'phpstan'], "\n", "Fatal\n", 255, "\n", "\nFatal\n"],
            'JSON without issues'                          => [['type' => 'phpstan'], '{"files":[]}', "Note\n", 0, '', null],
            'JSON with issues that do not fail the job'    => [['type' => 'phpstan', 'ignore-errors-on-exit' => true], $json, '', 1, $listing, null],
            'a job without JSON keeps its text'            => [['type' => 'local-script'], "boom\n", "Note\n", 1, "boom\n", "boom\nNote\n"],
            'a job without JSON that ends well'            => [['type' => 'local-script'], "done\n", '', 0, "done\n", null],
            'a fixer that applies its fixes keeps its text' => [['type' => 'php-cs-fixer'], "1) src/Foo.php\n", '', 0, "1) src/Foo.php\n", null],
        ];
    }

    /**
     * @test
     * @dataProvider consoleCases
     *
     * @param array<string, mixed> $jobConfig
     */
    public function the_console_shows_the_issues_and_not_the_json_of_the_reports(
        array $jobConfig,
        string $stdout,
        string $stderr,
        int $exitCode,
        string $printed,
        ?string $errorBody
    ): void {
        $script = sprintf(
            "sh -c 'echo %s | base64 -d; echo %s | base64 -d >&2; exit %d'",
            base64_encode($stdout),
            base64_encode($stderr),
            $exitCode
        );
        $spy = new OutputHandlerSpy();
        $executor = new FlowExecutor($spy);
        $executor->setStructuredFormat(true);

        $result = $executor->execute(new FlowPlan('test', [$this->jobRunning($script, $jobConfig)], new OptionsConfiguration(false, 1)));

        $this->assertSame([$printed, $stderr], [$this->printedOn(false, $spy), $this->printedOn(true, $spy)]);
        $this->assertSame($errorBody === null ? [] : [$errorBody], array_column($spy->errorJobs, 'output'));
        $this->assertSame($stdout . $stderr, $result->getJobResults()[0]->getOutput());
    }

    private function printedOn(bool $stderr, OutputHandlerSpy $spy): string
    {
        return implode('', array_column(array_filter($spy->outputs, static function (array $entry) use ($stderr): bool {
            return $entry['isStderr'] === $stderr;
        }), 'chunk'));
    }

    /**
     * A job of the given type that runs $script instead of its tool.
     *
     * @param array<string, mixed> $config
     */
    private function jobRunning(string $script, array $config): JobAbstract
    {
        $jobConfig = new JobConfiguration('job', $config['type'], $config + ['paths' => ['src'], 'script' => $script]);
        if ($config['type'] === 'local-script') {
            return new CustomJob($jobConfig);
        }
        if ($config['type'] === 'php-cs-fixer') {
            $job = new class ($jobConfig) extends PhpCsFixerJob {
                public string $script = '';
                public function buildCommand(): string
                {
                    return $this->script;
                }
            };
        } else {
            $job = new class ($jobConfig) extends PhpstanJob {
                public string $script = '';
                public function buildCommand(): string
                {
                    return $this->script;
                }
            };
        }
        $job->script = $script;
        return $job;
    }

    /**
     * Returns a PhpstanJob subclass whose `buildCommand()` produces $raw on
     * stdout and exits 1, irrespective of the real `applyStructuredOutputFormat()`
     * the executor invokes when structuredFormat=true (those args would feed a
     * real phpstan binary; here we short-circuit with sh).
     */
    private function phpstanJobEmitting(string $raw): PhpstanJob
    {
        $job = new class (new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']])) extends PhpstanJob {
            public string $rawPayload = '';
            public function buildCommand(): string
            {
                $b64 = base64_encode($this->rawPayload);
                return "sh -c 'echo {$b64} | base64 -d; exit 1'";
            }
        };
        $job->rawPayload = $raw;
        return $job;
    }

    /**
     * Returns a CustomJob (type=local-script — not in ToolOutputParserRegistry)
     * that emits $raw and exits 1.
     */
    private function localScriptJobEmitting(string $raw): CustomJob
    {
        $b64 = base64_encode($raw);
        return new CustomJob(new JobConfiguration(
            'my_local_script',
            'local-script',
            ['script' => "sh -c 'echo {$b64} | base64 -d; exit 1'"]
        ));
    }
}
