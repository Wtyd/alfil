<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\ToolOutputParser\RectorOutputParser;

/**
 * Factor table: factors-feat45.md (rows 9-10).
 */
class RectorOutputParserTest extends UnitTestCase
{
    use FixtureOutput;

    /** @test */
    public function each_pending_change_and_each_error_is_an_issue(): void
    {
        $issues = (new RectorOutputParser())->parse($this->fixture('rector/D_json_changes_and_error.stdout'), 'rector');

        $this->assertCount(3, $issues);
        $this->assertSame(['src/F.php', 7, 'LongArrayToShortArrayRector', 'warning'], [
            $issues[0]->getFile(), $issues[0]->getLine(), $issues[0]->getRuleId(), $issues[0]->getSeverity(),
        ]);
        $this->assertSame(13, $issues[1]->getLine());
        $this->assertSame(['src/G.php', 3, 'RectorError', 'error'], [
            $issues[2]->getFile(), $issues[2]->getLine(), $issues[2]->getRuleId(), $issues[2]->getSeverity(),
        ]);
        $this->assertSame("Syntax error, unexpected '{', expecting T_VARIABLE", $issues[2]->getMessage());
    }

    public function noIssues(): array
    {
        return [
            'no changes' => ['{"totals":{"changed_files":0,"errors":0}}'],
            'empty'      => [''],
            'text'       => ['[OK] Rector is done!'],
            'change without line' => ['{"file_diffs":[{"file":"a.php","changes":[{"rector":"X"}]}]}'],
        ];
    }

    /**
     * @test
     * @dataProvider noIssues
     */
    public function an_output_without_issues_gives_none(string $stdout): void
    {
        $this->assertSame([], (new RectorOutputParser())->parse($stdout, 'rector'));
    }
}
