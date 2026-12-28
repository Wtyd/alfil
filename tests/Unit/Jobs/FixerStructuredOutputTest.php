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
            'php-cs-fixer checking' => ['php-cs-fixer', ['dry-run' => true], true, '--diff --format=gitlab'],
            'php-cs-fixer fixing'   => ['php-cs-fixer', [], false, ''],
            // Without `-v`, its report names the files and not the rules they break.
            'pint checking'         => ['pint', ['test' => true], true, '--format=json -v'],
            'pint checking · other-arguments' => ['pint', ['test' => true, 'other-arguments' => '--bail'], true, '--format=json -v'],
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
        $words = explode(' ', $after);
        $this->assertSame(explode(' ', $flags), array_values(array_diff($words, explode(' ', $before))));
        $this->assertSame(explode(' ', $before), array_values(array_diff($words, explode(' ', $flags))));
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public function fixersWithAFormatOfTheirOwn(): array
    {
        return [
            'php-cs-fixer' => ['php-cs-fixer', ['dry-run' => true, 'format' => 'txt'], 'fix --dry-run --diff --format=gitlab src'],
            'pint'         => ['pint', ['test' => true, 'format' => 'txt'], '--test --format=json -v src'],
            'rector'       => ['rector', ['dry-run' => true, 'output-format' => 'console'], 'process --dry-run --output-format=json src'],
        ];
    }

    /**
     * The format declared in the job is for the console: the reports could not read it.
     *
     * @test
     * @dataProvider fixersWithAFormatOfTheirOwn
     */
    public function the_report_format_takes_the_place_of_the_one_in_the_job(string $type, array $keys, string $arguments): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration('job', $type, ['executable-path' => 'tool', 'paths' => ['src']] + $keys));

        $this->assertTrue($job->applyStructuredOutputFormat());
        $this->assertSame("tool $arguments", $job->buildCommand());
    }
}
