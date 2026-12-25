<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Doubles\OutputHandlerSpy;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * What a job that rewrites files prints is what it has just fixed, not what is
 * left to fix: it stays out of the Code Climate and SARIF reports, which read
 * `JobResult::getStdout()`. The job asks for no report of its own in that mode,
 * but a `format` written by hand in the job made the tool print one anyway.
 *
 * Factors:
 *   - the tool: php-cs-fixer / pint / rector (fixers with a parser) / phpstan (never fixes)
 *   - the mode: checks (`dry-run`, `test`) / applies its fixes
 *   - a report format written by hand in the job: no / yes
 *
 * Not on Windows: the tool is a POSIX shell script.
 *
 * @requires OS Linux|Darwin
 */
class FlowExecutorFixerReportTest extends UnitTestCase
{
    private const REPORT = '[{"check_name":"x"}]';

    private string $tool = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Prints a report whatever it is asked, as a tool given a format does.
        $this->tool = sys_get_temp_dir() . '/alfil-fixer-' . bin2hex(random_bytes(6));
        file_put_contents($this->tool, "#!/bin/sh\necho '" . self::REPORT . "'\nexit 1\n");
        chmod($this->tool, 0755);
    }

    protected function tearDown(): void
    {
        @unlink($this->tool);
        parent::tearDown();
    }

    public function jobsProvider(): array
    {
        return [
            // type, arguments, is what it prints kept for the reports?
            'php-cs-fixer, checks'                          => ['php-cs-fixer', ['dry-run' => true], true],
            'php-cs-fixer, applies'                         => ['php-cs-fixer', [], false],
            'php-cs-fixer, applies, with a format by hand'  => ['php-cs-fixer', ['format' => 'gitlab'], false],
            'pint, checks'                                  => ['pint', ['test' => true], true],
            'pint, applies'                                 => ['pint', [], false],
            'pint, applies, with a format by hand'          => ['pint', ['format' => 'json'], false],
            'rector, checks'                                => ['rector', ['dry-run' => true], true],
            'rector, applies, with a format by hand'        => ['rector', ['output-format' => 'json'], false],
            'phpstan, which never rewrites a file'          => ['phpstan', [], true],
        ];
    }

    /**
     * @test
     * @dataProvider jobsProvider
     *
     * @param array<string, mixed> $arguments
     */
    public function what_a_job_that_applies_fixes_prints_stays_out_of_the_reports(string $type, array $arguments, bool $kept): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration(
            'job',
            $type,
            $arguments + ['executable-path' => $this->tool, 'paths' => ['src']]
        ));
        $executor = new FlowExecutor(new OutputHandlerSpy());
        $executor->setStructuredFormat(true);

        $result = $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration(false, 1)));

        $this->assertSame($kept ? self::REPORT . "\n" : null, $result->getJobResults()[0]->getStdout());
    }
}
