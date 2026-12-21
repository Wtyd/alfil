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
