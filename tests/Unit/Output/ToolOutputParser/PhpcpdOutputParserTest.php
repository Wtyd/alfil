<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\ToolOutputParser\PhpcpdOutputParser;

/**
 * Factor table: factors-feat45.md (rows 1-3).
 */
class PhpcpdOutputParserTest extends UnitTestCase
{
    use FixtureOutput;

    /** @test */
    public function a_clone_in_three_files_and_twice_in_one_gives_one_issue_per_position(): void
    {
        $issues = (new PhpcpdOutputParser())->parse($this->fixture('phpcpd/C_clones_three_files_and_same_file.stdout'), 'phpcpd');

        $this->assertSame(
            ['src/A.php:5-19', 'src/B.php:5-19', 'src/C.php:5-19', 'src/D.php:5-19', 'src/D.php:21-35'],
            array_map(function (CodeIssue $issue): string {
                return $issue->getFile() . ':' . $issue->getLine() . '-' . $issue->getEndLine();
            }, $issues)
        );
        $this->assertSame(
            'Lines 21-35 are duplicated in src/A.php:5-19, src/B.php:5-19, src/C.php:5-19, src/D.php:5-19.',
            $issues[4]->getMessage()
        );
        $this->assertSame('DuplicatedCode', $issues[0]->getRuleId());
        $this->assertSame('warning', $issues[0]->getSeverity());
    }

    /** @test */
    public function no_two_issues_share_a_fingerprint_when_a_position_is_in_two_clones(): void
    {
        $stdout = $this->fixture('phpcpd/D_clones_repo.stdout');
        $issues = (new PhpcpdOutputParser())->parse($stdout, 'phpcpd');

        $positions = array_map(function (CodeIssue $issue): string {
            return $issue->getFile() . ':' . $issue->getLine();
        }, $issues);
        $this->assertCount(155, $issues);
        $this->assertLessThan(count($positions), count(array_unique($positions)), 'The fixture must repeat a position.');
        $fingerprints = array_map(function (CodeIssue $issue): string {
            return $issue->getFingerprint();
        }, $issues);
        $this->assertCount(count($issues), array_unique($fingerprints));
    }

    /** @test */
    public function clone_blocks_without_their_banner_are_read_the_same(): void
    {
        $stdout = "  - /x/a.php:1-9 (8 lines)\n    /x/b.php:3-11\n  - /x/c.php:2-6 (4 lines)\n    /x/d.php:7-11\n";

        $this->assertCount(4, (new PhpcpdOutputParser())->parse($stdout, 'phpcpd'));
    }

    /**
     * @test
     * Row 30: nothing but the `- ` of its head tells a clone from the one before it,
     * the last one has no line after it to close it, and the reason of the
     * demoted one comes with a space before the bracket.
     */
    public function two_clones_in_a_row_are_told_apart_up_to_the_last_line_of_the_output(): void
    {
        $stdout = "  - a.php:1-9 (8 lines) [demoted: table ]\n    b.php:3-11\n  - c.php:2-6 (4 lines)\n    d.php:7-11";

        $issues = (new PhpcpdOutputParser())->parse($stdout, 'phpcpd');

        $this->assertSame([
            'Lines 1-9 are duplicated in b.php:3-11. Demoted: table.',
            'Lines 3-11 are duplicated in a.php:1-9. Demoted: table.',
            'Lines 2-6 are duplicated in d.php:7-11.',
            'Lines 7-11 are duplicated in c.php:2-6.',
        ], array_map(static function (CodeIssue $issue): string {
            return $issue->getMessage();
        }, $issues));
    }

    /**
     * @test
     * @dataProvider sebastianFixtures
     * Row 15: the sebastian/phpcpd output gives the same issues, field by field,
     * as before phpcpd-next was read.
     */
    public function the_sebastian_phpcpd_output_gives_the_same_issues_as_before(string $name): void
    {
        $issues = (new PhpcpdOutputParser())->parse($this->fixture("phpcpd/$name.stdout"), 'phpcpd');

        $this->assertSame(
            json_decode($this->fixture("phpcpd/$name.issues.json"), true),
            array_map(function (CodeIssue $issue): array {
                return [
                    'file'        => $issue->getFile(),
                    'line'        => $issue->getLine(),
                    'endLine'     => $issue->getEndLine(),
                    'column'      => $issue->getColumn(),
                    'message'     => $issue->getMessage(),
                    'ruleId'      => $issue->getRuleId(),
                    'severity'    => $issue->getSeverity(),
                    'tool'        => $issue->getToolName(),
                    'fingerprint' => $issue->getFingerprint(),
                ];
            }, $issues)
        );
    }

    public function sebastianFixtures(): array
    {
        return [
            'clone in three files and twice in one' => ['C_clones_three_files_and_same_file'],
            'repo with positions in two clones'     => ['D_clones_repo'],
        ];
    }

    /**
     * Rows 16-21: real phpcpd-next 2.0.1 outputs. Expected: position => severity,
     * in the order of the report.
     */
    public function phpcpdNextFixtures(): array
    {
        $w = 'warning';
        $i = 'info';
        $space = 'src/with space/E (copy).php:3-19';

        return [
            '#16 four clones, a path with spaces' => ['B_clones', [
                'src/A.php:5-19' => $w, 'src/D.php:20-34' => $w,
                'src/A.php:3-18' => $w, 'src/D.php:3-18' => $w,
                'src/A.php:3-19' => $w, 'src/B.php:3-19' => $w, 'src/C.php:3-19' => $w, $space => $w,
                'config/a.php:3-44' => $w, 'config/b.php:3-44' => $w,
            ]
            ],
            '#17 partly acknowledged, --verbose' => ['C_acknowledged_partial_verbose', [
                'src/A.php:5-19' => $i, 'src/D.php:20-34' => $i,
                'src/A.php:3-18' => $w, 'src/D.php:3-18' => $w,
                'src/A.php:3-19' => $i, 'src/B.php:3-19' => $i, 'src/C.php:3-19' => $i, $space => $i,
                'config/a.php:3-44' => $w, 'config/b.php:3-44' => $w,
            ]
            ],
            '#18 all acknowledged' => ['D_all_demoted', [
                'src/A.php:5-19' => $i, 'src/D.php:20-34' => $i,
                'src/A.php:3-18' => $i, 'src/D.php:3-18' => $i,
                'src/A.php:3-19' => $i, 'src/B.php:3-19' => $i, 'src/C.php:3-19' => $i, $space => $i,
                'config/a.php:3-44' => $i, 'config/b.php:3-44' => $i,
            ]
            ],
            '#19 several tags, negative score' => ['E_tags_and_scores', [
                'src/G.php:7-17' => $i, 'src/H.php:7-17' => $i,
                'src/F.php:3-19' => $i, 'src/H.php:3-19' => $i,
                'src/I.php:3-13' => $w, 'src/J.php:3-13' => $w,
                'src/F.php:7-17' => $i, 'src/G.php:7-17#2' => $i, 'src/H.php:7-17#2' => $i,
                'src/F.php:3-11' => $i, 'src/G.php:3-11' => $i,
            ]
            ],
            '#20 triage and orphans' => ['F_triage_and_orphans', ['config/a.php:3-44' => $w, 'config/b.php:3-44' => $w]],
            '#21 no clones, orphans'  => ['A_clean', []],
        ];
    }

    /**
     * @test
     * @dataProvider phpcpdNextFixtures
     * @param array<string, string> $expected
     */
    public function the_phpcpd_next_output_gives_one_issue_per_position_and_demotes_the_acknowledged(
        string $name,
        array $expected
    ): void {
        $issues = (new PhpcpdOutputParser())->parse($this->fixture("phpcpd-next/$name.stdout"), 'phpcpd');

        $this->assertSame($expected, $this->severityByPosition($issues));
    }

    /** @test The demoted ones say why, as phpcpd-next's own SARIF does. */
    public function a_demoted_clone_says_why_in_its_message(): void
    {
        $issues = (new PhpcpdOutputParser())->parse($this->fixture('phpcpd-next/C_acknowledged_partial_verbose.stdout'), 'phpcpd');

        $this->assertSame('Lines 5-19 are duplicated in src/D.php:20-34. Demoted: acknowledged.', $issues[0]->getMessage());
        $this->assertSame('Lines 3-18 are duplicated in src/D.php:3-18.', $issues[2]->getMessage());
        $this->assertSame('DuplicatedCode', $issues[0]->getRuleId());
    }

    /**
     * Rows 22-25: the head of a clone, synthetic, with what can follow `(N lines)`.
     */
    public function cloneHeads(): array
    {
        return [
            '#22 README order: score, then tag' => ['(8 lines) +2.56 [demoted: acknowledged]', 'info', ' Demoted: acknowledged.'],
            '#22 real order: tag, then score'   => ['(8 lines) [demoted: acknowledged] +2.56', 'info', ' Demoted: acknowledged.'],
            '#23 another reason'                => ['(8 lines) [demoted: table] +0.40', 'info', ' Demoted: table.'],
            '#24 a tag and no score'            => ['(8 lines) [reordered]', 'warning', ''],
            '#24 a score and no tag'            => ['(8 lines) -0.31', 'warning', ''],
            '#24 a tag with parentheses'        => ['(8 lines) [literals differ (2)] +2.56', 'warning', ''],
            '#24 several tags'                  => ['(8 lines) [reordered] [inconsistent] [demoted: acknowledged] +1.82', 'info', ' Demoted: acknowledged.'],
            '#24 an integer score'              => ['(8 lines) +3', 'warning', ''],
        ];
    }

    /**
     * @test
     * @dataProvider cloneHeads
     */
    public function the_head_of_a_clone_is_read_whatever_follows_its_size(string $tail, string $severity, string $why): void
    {
        $stdout = "  - src/a.php:1-9 $tail\n    src/b.php:3-11\n";

        $issues = (new PhpcpdOutputParser())->parse($stdout, 'phpcpd');

        $this->assertSame(['src/a.php:1-9' => $severity, 'src/b.php:3-11' => $severity], $this->severityByPosition($issues));
        $this->assertSame("Lines 1-9 are duplicated in src/b.php:3-11.$why", $issues[0]->getMessage());
    }

    /** @test Row 25: anything else after the size is not a head, as before. */
    public function a_head_followed_by_something_else_is_not_a_position(): void
    {
        $stdout = "  - src/a.php:1-9 (8 lines) foo\n    src/b.php:3-11\n";

        $this->assertSame([], (new PhpcpdOutputParser())->parse($stdout, 'phpcpd'));
    }

    /**
     * @param CodeIssue[] $issues
     * @return array<string, string> position => severity; a position seen again gets `#2`
     */
    private function severityByPosition(array $issues): array
    {
        $byPosition = [];
        foreach ($issues as $issue) {
            $key = $issue->getFile() . ':' . $issue->getLine() . '-' . $issue->getEndLine();
            $byPosition[isset($byPosition[$key]) ? "$key#2" : $key] = $issue->getSeverity();
        }
        return $byPosition;
    }

    public function noIssues(): array
    {
        return [
            'no clones' => ["phpcpd 6.0.3 by Sebastian Bergmann.\n\nNo clones found.\n"],
            'empty'     => [''],
            'garbage'   => ['Fatal error: something'],
            'a single position is not a clone' => ["  - /x/a.php:1-9 (8 lines)\n"],
        ];
    }

    /**
     * @test
     * @dataProvider noIssues
     */
    public function an_output_with_no_clones_gives_no_issues(string $stdout): void
    {
        $this->assertSame([], (new PhpcpdOutputParser())->parse($stdout, 'phpcpd'));
    }
}
