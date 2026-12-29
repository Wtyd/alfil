<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Unit\Output\ToolOutputParser\FixtureOutput;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Output\CodeClimateResultFormatter;

class CodeClimateResultFormatterTest extends UnitTestCase
{
    use FixtureOutput;

    /** @test */
    function it_produces_valid_code_climate_json()
    {
        $phpstanStdout = json_encode([
            'totals' => ['errors' => 1],
            'files' => [
                'src/User.php' => [
                    'messages' => [['message' => 'Method not found', 'line' => 14]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, 'output', '1s', false, null, 'phpstan', 1, ['src'], false, null, $phpstanStdout),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $json = $formatter->format($result);
        $data = json_decode($json, true);

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('Method not found', $data[0]['description']);
        $this->assertSame('phpstan', $data[0]['check_name']);
        $this->assertSame('major', $data[0]['severity']);
        $this->assertSame('src/User.php', $data[0]['location']['path']);
        $this->assertSame(14, $data[0]['location']['lines']['begin']);
        $this->assertNotEmpty($data[0]['fingerprint']);
    }

    /** @test */
    function it_aggregates_issues_from_multiple_tools()
    {
        $phpstanStdout = json_encode([
            'files' => ['src/A.php' => ['messages' => [['message' => 'err1', 'line' => 1]]]],
        ]);
        $phpcsStdout = json_encode([
            'files' => ['src/B.php' => ['messages' => [
                ['message' => 'err2', 'line' => 2, 'column' => 1, 'source' => 'PSR12.Rule', 'type' => 'ERROR'],
            ]
            ]
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
            new JobResult('phpcs_src', false, '', '1s', false, null, 'phpcs', 1, [], false, null, $phpcsStdout),
        ], '2s');

        $formatter = new CodeClimateResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertCount(2, $data);
        $this->assertSame('phpstan', $data[0]['check_name']);
        $this->assertSame('PSR12.Rule', $data[1]['check_name']);
    }

    /**
     * JSON does not admit the bytes of a file name in latin-1. They cost the
     * report that character, and not the issues of every tool.
     *
     * @test
     */
    function a_file_name_that_is_not_utf8_does_not_empty_the_report()
    {
        $phpstanStdout = json_encode(['files' => ['src/A.php' => ['messages' => [['message' => 'err', 'line' => 1]]]]]);
        $phpcpdStdout = "Found 1 clones with 31 duplicated lines in 2 files:\n\n"
            . "  - src/B.php:2-33 (31 lines)\n    src/Espa\xf1a.php:2-33\n";
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
            new JobResult('phpcpd_src', false, '', '1s', false, null, 'phpcpd', 1, [], false, null, $phpcpdStdout),
        ], '2s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $paths = array_column(array_column($data, 'location'), 'path');
        $this->assertSame(['src/A.php', 'src/B.php', "src/Espa\u{FFFD}a.php"], $paths);
    }

    /** @test */
    function it_skips_unsupported_tools()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpunit', true, 'OK', '1s', false, null, 'phpunit', 0, [], false, null, 'not json'),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertSame([], $data);
    }

    /** @test */
    function it_returns_empty_array_when_no_issues()
    {
        $phpstanStdout = json_encode(['totals' => ['errors' => 0], 'files' => []]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, '', '1s', false, null, 'phpstan', 0, [], false, null, $phpstanStdout),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertSame([], $data);
    }

    /** @test */
    function fingerprints_are_deterministic()
    {
        $stdout = json_encode([
            'files' => ['src/A.php' => ['messages' => [['message' => 'err', 'line' => 1]]]],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $stdout),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $data1 = json_decode($formatter->format($result), true);
        $data2 = json_decode($formatter->format($result), true);

        $this->assertSame($data1[0]['fingerprint'], $data2[0]['fingerprint']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    function firstIssueOfEachTool(): array
    {
        return [
            'psalm'         => ['psalm', 'psalm/F_json_errors.stdout', 'f1902fa53059b44884a38378f97fa215'],
            'phpmd'         => ['phpmd', 'phpmd/F_json_errors.stdout', 'cc325513f036c7574a960327a904915b'],
            'parallel-lint' => ['parallel-lint', 'parallel-lint/F_json_errors.stdout', 'ca0eae5cc9b5f0aa4256ffb845235b09'],
            'php-cs-fixer'  => ['php-cs-fixer', 'php-cs-fixer/D_gitlab_diff.stdout', '5fce78bba27a4eeb6cfa64fd607729b5'],
            'rector'        => ['rector', 'rector/D_json_changes_and_error.stdout', 'bb755f01b71e0a7d43cf49e8d1b66f8b'],
            'phpcpd'        => ['phpcpd', 'phpcpd-next/E_tags_and_scores.stdout', 'f648223ce9b7badf5a4ab3538746ed3a'],
        ];
    }

    /**
     * GitLab matches the issues of two pipelines by this value. If it changes, the
     * first merge request after updating Alfil shows all of them as new: change it
     * only on purpose, and say so in the changelog. phpstan and phpcs are not here
     * because theirs depends on the folder of the project; on Windows, that of
     * phpmd does too.
     *
     * @test
     * @dataProvider firstIssueOfEachTool
     * @requires OS Linux|Darwin
     */
    function the_fingerprint_of_an_issue_does_not_change_from_one_version_to_the_next(string $tool, string $sample, string $fingerprint)
    {
        $job = new JobResult('job', false, '', '1s', false, null, $tool, 1, ['src'], false, null, $this->fixture($sample));

        $issues = json_decode((new CodeClimateResultFormatter())->format(new FlowResult('qa', [$job], '1s')), true);

        $this->assertSame($fingerprint, $issues[0]['fingerprint']);
    }

    /** @test */
    function it_relativizes_absolute_paths_within_cwd()
    {
        $cwd = getcwd();
        $absolutePath = $cwd . '/src/errors/SyntaxError.php';

        $phpstanStdout = json_encode([
            'files' => [
                $absolutePath => [
                    'messages' => [['message' => 'Boom', 'line' => 7]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $this->assertSame('src/errors/SyntaxError.php', $data[0]['location']['path']);
    }

    /** @test */
    function it_keeps_paths_outside_cwd_unchanged()
    {
        $outsidePath = '/tmp/out-of-project/File.php';

        $phpstanStdout = json_encode([
            'files' => [
                $outsidePath => [
                    'messages' => [['message' => 'Boom', 'line' => 1]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $this->assertSame($outsidePath, $data[0]['location']['path']);
    }

    /** @test */
    function it_keeps_already_relative_paths_unchanged()
    {
        $phpstanStdout = json_encode([
            'files' => [
                'src/Relative.php' => [
                    'messages' => [['message' => 'Boom', 'line' => 1]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $this->assertSame('src/Relative.php', $data[0]['location']['path']);
    }

    /** @test */
    function it_maps_severities_correctly()
    {
        // PHPCS produces both errors and warnings
        $phpcsStdout = json_encode([
            'files' => ['f.php' => ['messages' => [
                ['message' => 'e', 'line' => 1, 'source' => 'r1', 'type' => 'ERROR'],
                ['message' => 'w', 'line' => 2, 'source' => 'r2', 'type' => 'WARNING'],
            ]
            ]
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpcs', false, '', '1s', false, null, 'phpcs', 1, [], false, null, $phpcsStdout),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertSame('major', $data[0]['severity']);
        $this->assertSame('minor', $data[1]['severity']);
    }


    /** @test */
    function it_skips_jobs_whose_tool_type_has_no_registered_parser()
    {
        // When getParser() returns null for an unknown type, the formatter
        // must skip the job — without the guard, the function would call
        // parse() on a null object and crash.
        $result = new FlowResult('qa', [
            new JobResult('custom_unknown', false, 'output', '1s', false, null, 'unknown_tool', 1, [], false, null, '{"some":"data"}'),
        ], '1s');

        $formatter = new CodeClimateResultFormatter();
        $json = $formatter->format($result);
        $data = json_decode($json, true);

        $this->assertSame([], $data);
    }

    /**
     * The parser-less job is stepped over, not a stop sign: a job declared
     * after it still contributes its issues. A lone unparseable job cannot
     * tell `continue` from `break` — both yield an empty report — so the
     * fixture puts the unknown type *first* and a parseable one behind it.
     *
     * @test
     */
    function a_job_without_parser_does_not_drop_the_issues_of_the_jobs_after_it()
    {
        $phpstanStdout = json_encode([
            'files' => ['src/User.php' => ['messages' => [['message' => 'Method not found', 'line' => 14]]]],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('custom_unknown', false, '', '1s', false, null, 'unknown_tool', 1, [], false, null, '{"some":"data"}'),
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $this->assertCount(1, $data);
        $this->assertSame('Method not found', $data[0]['description']);
        $this->assertSame('src/User.php', $data[0]['location']['path']);
    }
    /**
     * A job that printed nothing is stepped over the same way: the jobs
     * declared after it keep their issues.
     *
     * @test
     * @dataProvider emptyStdouts
     */
    function a_job_without_output_does_not_drop_the_issues_of_the_jobs_after_it(?string $stdout)
    {
        $phpstanStdout = json_encode([
            'files' => ['src/User.php' => ['messages' => [['message' => 'Method not found', 'line' => 14]]]],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_tests', true, '', '1s', false, null, 'phpstan', 0, [], false, null, $stdout),
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $data = json_decode((new CodeClimateResultFormatter())->format($result), true);

        $this->assertSame(['Method not found'], array_column($data, 'description'));
    }

    /** @return array<string, array{0: ?string}> */
    function emptyStdouts(): array
    {
        return [
            'no stdout captured' => [null],
            'empty stdout'       => [''],
        ];
    }

    /** @test */
    function output_uses_pretty_printed_json_with_unescaped_unicode_and_slashes()
    {
        // Kills BitwiseOr mutants at line 57 on the JSON encoding flags.
        // JSON_PRETTY_PRINT introduces newlines + indentation;
        // JSON_UNESCAPED_SLASHES keeps `/` literal in paths;
        // JSON_UNESCAPED_UNICODE keeps non-ASCII characters readable.
        // Removing any flag changes the byte sequence and a strict
        // assertion catches it.
        $phpstanStdout = json_encode([
            'files' => [
                'src/usuário.php' => [
                    'messages' => [['message' => 'msg', 'line' => 1]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $json = (new CodeClimateResultFormatter())->format($result);

        // PRETTY_PRINT: there must be newlines and indentation.
        $this->assertStringContainsString("\n", $json);
        $this->assertStringContainsString('    "', $json);

        // UNESCAPED_SLASHES: paths keep their literal '/'.
        $this->assertStringContainsString('src/usuário.php', $json);
        $this->assertStringNotContainsString('src\\/usuário.php', $json);

        // UNESCAPED_UNICODE: the 'á' must NOT be encoded as á.
        $this->assertStringNotContainsString('\\u00e1', $json);
    }
}
