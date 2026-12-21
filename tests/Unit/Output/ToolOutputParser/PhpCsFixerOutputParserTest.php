<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\ToolOutputParser\PhpCsFixerOutputParser;

/**
 * Factor table: factors-feat45.md (rows 4-6).
 */
class PhpCsFixerOutputParserTest extends UnitTestCase
{
    use FixtureOutput;

    /** @test */
    public function the_gitlab_report_gives_one_issue_per_rule(): void
    {
        $issues = (new PhpCsFixerOutputParser())->parse($this->fixture('php-cs-fixer/D_gitlab_diff.stdout'), 'php-cs-fixer');

        $this->assertCount(6, $issues);
        $this->assertSame('src/E.php', $issues[0]->getFile());
        $this->assertSame(2, $issues[0]->getLine());
        $this->assertSame(5, $issues[0]->getEndLine());
        $this->assertSame('class_definition', $issues[0]->getRuleId());
        $this->assertSame(
            'Whitespace around the keywords of a class, trait, enum or interfaces definition should be one space.',
            $issues[0]->getMessage()
        );
        $this->assertSame('warning', $issues[0]->getSeverity());
    }

    /** @test */
    public function a_report_without_lines_points_at_line_one(): void
    {
        $stdout = (string) json_encode([[
            'check_name' => 'PHP-CS-Fixer.array_syntax',
            'description' => 'Arrays.',
            'location' => ['path' => 'src/A.php', 'lines' => ['begin' => 0, 'end' => 0]],
        ]
        ]);

        $issue = (new PhpCsFixerOutputParser())->parse($stdout, 'php-cs-fixer')[0];

        $this->assertSame(1, $issue->getLine());
        $this->assertNull($issue->getEndLine());
    }

    public function noIssues(): array
    {
        return [
            'clean' => ['[]'],
            'empty' => [''],
            'text output of a fix run' => ["Loaded config default.\n   1) src/A.php\n"],
            'entry without location' => ['[{"check_name":"PHP-CS-Fixer.x"}]'],
        ];
    }

    /**
     * @test
     * @dataProvider noIssues
     */
    public function an_output_without_issues_gives_none(string $stdout): void
    {
        $this->assertSame([], (new PhpCsFixerOutputParser())->parse($stdout, 'php-cs-fixer'));
    }
}
