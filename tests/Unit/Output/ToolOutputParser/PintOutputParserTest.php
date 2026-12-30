<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\ToolOutputParser\PintOutputParser;

/**
 * Factor table: factors-feat45.md (rows 7, 7b, 7c, 8 and 27).
 */
class PintOutputParserTest extends UnitTestCase
{
    use FixtureOutput;

    /** The same file, which breaks nine rules, in the three ways Pint has reported it. */
    public function reports(): array
    {
        return [
            'run by an AI agent'                    => ['pint/A_test_json.stdout'],
            'run by anyone else'                    => ['pint/B_test_json_v.stdout'],
            'up to 1.27, which names the full path' => ['pint/C_test_json_v_1.20.stdout'],
        ];
    }

    /**
     * @test
     * @dataProvider reports
     */
    public function the_report_gives_one_issue_per_file_and_rule_on_line_one(string $report): void
    {
        $issues = (new PintOutputParser())->parse($this->fixture($report), 'pint');

        $this->assertCount(9, $issues);
        $this->assertSame('e.php', $issues[0]->getFile());
        $this->assertSame(1, $issues[0]->getLine());
        $this->assertSame('array_syntax', $issues[0]->getRuleId());
        $this->assertSame('warning', $issues[0]->getSeverity());
        $this->assertCount(9, array_unique(array_map(function ($issue): string {
            return $issue->getFingerprint();
        }, $issues)));
    }

    /** @test */
    public function a_file_without_fixers_does_not_stop_the_ones_after_it(): void
    {
        $stdout = '{"files":[{"name":"a.php"},{"name":"b.php","appliedFixers":["array_syntax"]}]}';

        $issues = (new PintOutputParser())->parse($stdout, 'pint');

        $this->assertCount(1, $issues);
        $this->assertSame('b.php', $issues[0]->getFile());
    }

    public function noIssues(): array
    {
        return [
            'passed' => ['{"tool":"pint","result":"passed"}'],
            'empty'  => [''],
            'text'   => ['  ✓ 3 files'],
            'files without fixers' => ['{"tool":"pint","result":"fail","files":[{"path":"a.php"}]}'],
            'files without fixers · without -v' => ['{"files":[{"name":"a.php"}],"time":{"total":0},"memory":0}'],
            'fixers without a file' => ['{"files":[{"appliedFixers":["array_syntax"]}]}'],
            'fixers that are not a list' => ['{"files":[{"name":"a.php","appliedFixers":"array_syntax"}]}'],
        ];
    }

    /**
     * @test
     * @dataProvider noIssues
     */
    public function an_output_without_issues_gives_none(string $stdout): void
    {
        $this->assertSame([], (new PintOutputParser())->parse($stdout, 'pint'));
    }
}
