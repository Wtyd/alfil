<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * php-cs-fixer, pint and rector report in a format the Code Climate and SARIF
 * reports read only while checking: applying fixes, the report would list
 * what was just fixed as pending. Factor table:
 * tests/Unit/Output/ToolOutputParser/factors-feat45.md (rows 11-12).
 */
class FixerStructuredOutputTest extends UnitTestCase
{
    public function fixers(): array
    {
        return [
            'php-cs-fixer checking' => ['php-cs-fixer', ['dry-run' => true], true, '--format=gitlab --diff'],
            'php-cs-fixer fixing'   => ['php-cs-fixer', [], false, ''],
            'pint checking'         => ['pint', ['test' => true], true, '--format=json'],
            'pint fixing'           => ['pint', [], false, ''],
            'rector checking'       => ['rector', ['dry-run' => true], true, '--output-format=json'],
            'rector fixing'         => ['rector', [], false, ''],
        ];
    }

    /**
     * @test
     * @dataProvider fixers
     */
    public function it_asks_for_the_report_format_only_while_checking(
        string $type,
        array $mode,
        bool $applied,
        string $flags
    ): void {
        $job = (new JobRegistry())->create(new JobConfiguration('job', $type, ['paths' => ['src']] + $mode));
        $before = $job->buildCommand();

        $this->assertTrue($job->supportsStructuredOutput());
        $this->assertSame($applied, $job->applyStructuredOutputFormat());

        $after = $job->buildCommand();
        if (!$applied) {
            $this->assertSame($before, $after);
            return;
        }
        foreach (explode(' ', $flags) as $flag) {
            $this->assertStringNotContainsString($flag, $before);
            $this->assertStringContainsString($flag, $after);
        }
    }
}
