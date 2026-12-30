<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\ToolOutputParser\RectorOutputParser;

/**
 * Factor table: factors-feat45.md (rows 9-10, 28 and 29).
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

    /** @test What cannot be placed is left out, and what comes after it is still read. */
    public function a_diff_or_a_change_that_cannot_be_placed_does_not_stop_the_ones_after_it(): void
    {
        $changes = [
            ['rector' => 'NoLine'],
            ['rector' => 'FirstLine', 'line' => 1],
            ['rector' => 'LineZero', 'line' => 0],
        ];
        $diffs = [
            ['changes' => [['rector' => 'NoFile', 'line' => 3]]],
            ['file' => 'a.php'],
            ['file' => 'b.php', 'changes' => 'NotAList'],
            ['file' => 'c.php', 'changes' => $changes],
        ];
        $stdout = (string) json_encode(['file_diffs' => $diffs]);

        $this->assertSame(
            [['c.php', 1, 'FirstLine'], ['c.php', 1, 'LineZero']],
            $this->positions((new RectorOutputParser())->parse($stdout, 'rector'))
        );
    }

    /** @test An error needs its message; without a line, or with line 0, it points at line 1. */
    public function an_error_without_message_is_left_out_and_one_without_line_points_at_line_one(): void
    {
        $errors = [
            ['file' => 'a.php'],
            ['file' => 'b.php', 'message' => 'no line'],
            ['file' => 'c.php', 'message' => 'line zero', 'line' => 0],
            ['file' => 'd.php', 'message' => 'first line', 'line' => 1],
        ];
        $stdout = (string) json_encode(['errors' => $errors]);

        $this->assertSame(
            [['b.php', 1, 'RectorError'], ['c.php', 1, 'RectorError'], ['d.php', 1, 'RectorError']],
            $this->positions((new RectorOutputParser())->parse($stdout, 'rector'))
        );
    }

    /**
     * @param CodeIssue[] $issues
     * @return array<int, array{string, int, string}> file, line and rule of each issue
     */
    private function positions(array $issues): array
    {
        return array_map(static function (CodeIssue $issue): array {
            return [$issue->getFile(), $issue->getLine(), $issue->getRuleId()];
        }, $issues);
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
