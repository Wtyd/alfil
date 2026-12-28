<?php

declare(strict_types=1);

namespace Tests\Unit\Output\CI;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Concerns\CapturesStdout;
use Wtyd\Alfil\Output\CI\GitHubActionsDecorator;
use Wtyd\Alfil\Output\HumanIssueFormatter;
use Wtyd\Alfil\Output\OutputHandler;
use Wtyd\Alfil\Output\ToolOutputParser\ToolOutputParserRegistry;

class GitHubActionsDecoratorTest extends UnitTestCase
{
    use CapturesStdout;

    /** @test */
    public function on_job_start_emits_group_and_delegates()
    {
        $inner = $this->createMock(OutputHandler::class);
        $inner->expects($this->once())->method('onJobStart')->with('phpstan_src');

        $decorator = new GitHubActionsDecorator($inner);

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobStart('phpstan_src');
        });

        $this->assertStringContainsString('::group::phpstan_src', $output);
    }

    /** @test */
    public function on_job_success_delegates_and_emits_endgroup()
    {
        $inner = $this->createMock(OutputHandler::class);
        $inner->expects($this->once())->method('onJobSuccess')->with('phpstan_src', '1.23s');

        $decorator = new GitHubActionsDecorator($inner);

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobSuccess('phpstan_src', '1.23s');
        });

        $this->assertStringContainsString('::endgroup::', $output);
    }

    /** @test */
    public function on_job_error_emits_annotations_and_endgroup()
    {
        $inner = $this->createMock(OutputHandler::class);
        $inner->expects($this->once())->method('onJobError');

        $errorOutput = "Error in src/User.php:14 - Method not found\nAnother line";

        $decorator = new GitHubActionsDecorator($inner);

        $output = $this->captureStdoutRaw(function () use ($decorator, $errorOutput) {
            $decorator->onJobError('phpstan_src', '500ms', $errorOutput);
        });

        $this->assertStringContainsString('::error file=src/User.php,line=14::', $output);
        $this->assertStringContainsString('::endgroup::', $output);
    }

    /** @test */
    public function on_job_error_without_file_pattern_emits_only_endgroup()
    {
        $inner = $this->createMock(OutputHandler::class);
        $inner->expects($this->once())->method('onJobError');

        $decorator = new GitHubActionsDecorator($inner);

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobError('phpunit', '2s', 'General failure without file references');
        });

        $this->assertStringNotContainsString('::error', $output);
        $this->assertStringContainsString('::endgroup::', $output);
    }

    /** @test */
    public function it_delegates_all_other_methods()
    {
        $inner = $this->createMock(OutputHandler::class);
        $inner->expects($this->once())->method('onFlowStart')->with(5);
        $inner->expects($this->once())->method('onJobSkipped')->with('phpcs', 'reason');
        $inner->expects($this->once())->method('flush');

        $decorator = new GitHubActionsDecorator($inner);
        $decorator->onFlowStart(5);
        $decorator->onJobSkipped('phpcs', 'reason');
        $decorator->flush();
    }

    /** @test */
    public function on_job_error_matches_on_line_pattern()
    {
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobError(
                'phpmd_src',
                '1s',
                'The method foo() in src/Service/Foo.php on line 42 has too many parameters.'
            );
        });

        $this->assertStringContainsString('::error file=src/Service/Foo.php,line=42::', $output);
    }

    /** @test */
    public function on_job_error_emits_one_annotation_per_matching_line()
    {
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $errorOutput = implode("\n", [
            'Header without file reference',
            ' src/A.php:10 first issue',
            ' src/B.php:20 second issue',
            'Trailing noise',
        ]);

        $output = $this->captureStdoutRaw(function () use ($decorator, $errorOutput) {
            $decorator->onJobError('phpstan_src', '1s', $errorOutput);
        });

        $this->assertSame(2, substr_count($output, '::error '));
        $this->assertStringContainsString('::error file=src/A.php,line=10::', $output);
        $this->assertStringContainsString('::error file=src/B.php,line=20::', $output);
    }

    /** @test */
    public function on_job_error_matches_nested_paths()
    {
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobError(
                'phpstan_src',
                '1s',
                ' src/Deep/Nested/Module/Service.php:123 something happened'
            );
        });

        $this->assertStringContainsString('::error file=src/Deep/Nested/Module/Service.php,line=123::', $output);
    }

    /**
     * @test
     *
     * With a report asked for, the body of the error is not what the tool wrote
     * but the listing Alfil makes of its JSON, which has the file in one line and
     * its issues below. The listing comes from the formatter, not from a copy of it.
     */
    public function every_issue_of_the_translated_listing_gives_an_annotation()
    {
        $issue = static function (int $line, string $message, string $rule, ?int $column = null): array {
            return ['line' => $line, 'message' => $message, 'source' => $rule] + ($column === null ? [] : ['column' => $column]);
        };
        $ofA = [$issue(3, 'With a column.', 'Rule.One', 5), $issue(7, 'As src/Other.php:12 says.', 'Rule.Two')];
        $ofTheView = [$issue(5, "In two\nlines.", 'Rule.Three'), $issue(9, 'The next one.', 'Rule.Four')];
        $report = ['files' => ['src/A.php' => ['messages' => $ofA], 'src/view.phtml' => ['messages' => $ofTheView]]];
        $listing = (new HumanIssueFormatter(new ToolOutputParserRegistry()))->format('phpcs', (string) json_encode($report));
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $output = $this->captureStdoutRaw(function () use ($decorator, $listing) {
            $decorator->onJobError('phpcs_src', '1s', (string) $listing);
        });

        $this->assertSame([
            '::error file=src/A.php,line=3::With a column.  [Rule.One]',
            '::error file=src/A.php,line=7::As src/Other.php:12 says.  [Rule.Two]',
            '::error file=src/view.phtml,line=5::In two',
            '::error file=src/view.phtml,line=9::The next one.  [Rule.Four]',
            '::endgroup::',
        ], explode("\n", trim($output)));
    }

    /** @test */
    public function a_row_like_those_of_the_listing_needs_its_file_above()
    {
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobError('script', '1s', "\n  line 3  of a script that has nothing to do with it\n");
        });

        $this->assertSame("::endgroup::\n", $output);
    }

    /** @test */
    public function on_job_error_does_not_match_non_php_files()
    {
        $decorator = new GitHubActionsDecorator($this->createMock(OutputHandler::class));

        $output = $this->captureStdoutRaw(function () use ($decorator) {
            $decorator->onJobError(
                'phpstan_src',
                '1s',
                ' src/config.yml:10 irrelevant for code annotation'
            );
        });

        $this->assertStringNotContainsString('::error file=', $output);
    }
}
