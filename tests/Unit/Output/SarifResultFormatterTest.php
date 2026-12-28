<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\Deprecation;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Output\SarifResultFormatter;

class SarifResultFormatterTest extends UnitTestCase
{
    /** @test */
    function it_produces_valid_sarif_structure()
    {
        $phpstanStdout = json_encode([
            'files' => [
                'src/User.php' => [
                    'messages' => [['message' => 'Method not found', 'line' => 14]],
                ],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, ['src'], false, null, $phpstanStdout),
        ], '1s');

        $formatter = new SarifResultFormatter();
        $json = $formatter->format($result);
        $data = json_decode($json, true);

        $this->assertSame('2.1.0', $data['version']);
        $this->assertStringContainsString('sarif-schema', $data['$schema']);
        $this->assertCount(1, $data['runs']);

        $run = $data['runs'][0];
        $this->assertSame('phpstan', $run['tool']['driver']['name']);
        $this->assertSame('https://phpstan.org', $run['tool']['driver']['informationUri']);
        $this->assertCount(1, $run['results']);

        $resultEntry = $run['results'][0];
        $this->assertSame('phpstan', $resultEntry['ruleId']);
        $this->assertSame('error', $resultEntry['level']);
        $this->assertSame('Method not found', $resultEntry['message']['text']);
        $this->assertSame('src/User.php', $resultEntry['locations'][0]['physicalLocation']['artifactLocation']['uri']);
        $this->assertSame(14, $resultEntry['locations'][0]['physicalLocation']['region']['startLine']);
    }

    /** @test */
    function it_groups_issues_by_tool_into_separate_runs()
    {
        $phpstanStdout = json_encode([
            'files' => ['src/A.php' => ['messages' => [['message' => 'e1', 'line' => 1]]]],
        ]);
        $phpcsStdout = json_encode([
            'files' => ['src/B.php' => ['messages' => [
                ['message' => 'e2', 'line' => 2, 'source' => 'PSR12.Rule', 'type' => 'ERROR'],
            ]
            ]
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
            new JobResult('phpcs', false, '', '1s', false, null, 'phpcs', 1, [], false, null, $phpcsStdout),
        ], '2s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertCount(2, $data['runs']);
        $this->assertSame('phpstan', $data['runs'][0]['tool']['driver']['name']);
        $this->assertSame('phpcs', $data['runs'][1]['tool']['driver']['name']);
    }

    /**
     * JSON does not admit the bytes of a file name in latin-1. They cost the
     * report that character, and not the issues of every tool.
     *
     * @test
     */
    function a_file_name_that_is_not_utf8_does_not_break_the_report()
    {
        $phpstanStdout = json_encode(['files' => ['src/A.php' => ['messages' => [['message' => 'err', 'line' => 1]]]]]);
        $phpcpdStdout = "Found 1 clones with 31 duplicated lines in 2 files:\n\n"
            . "  - src/B.php:2-33 (31 lines)\n    src/Espa\xf1a.php:2-33\n";
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
            new JobResult('phpcpd_src', false, '', '1s', false, null, 'phpcpd', 1, [], false, null, $phpcpdStdout),
        ], '2s');

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $this->assertSame('2.1.0', $data['version'] ?? null);
        $paths = array_map(static function (array $run): array {
            return array_map(static function (array $issue): string {
                return $issue['locations'][0]['physicalLocation']['artifactLocation']['uri'];
            }, $run['results']);
        }, $data['runs']);
        $this->assertSame([['src/A.php'], ['src/B.php', "src/Espa\u{FFFD}a.php"]], $paths);
    }

    /** @test */
    function it_deduplicates_rules_within_a_run()
    {
        $phpstanStdout = json_encode([
            'files' => [
                'src/A.php' => ['messages' => [['message' => 'err1', 'line' => 1]]],
                'src/B.php' => ['messages' => [['message' => 'err2', 'line' => 2]]],
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpstan', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $phpstanStdout),
        ], '1s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $rules = $data['runs'][0]['tool']['driver']['rules'];
        $this->assertCount(1, $rules);
        $this->assertSame('phpstan', $rules[0]['id']);

        $this->assertCount(2, $data['runs'][0]['results']);
        $this->assertSame(0, $data['runs'][0]['results'][0]['ruleIndex']);
        $this->assertSame(0, $data['runs'][0]['results'][1]['ruleIndex']);
    }

    /** @test */
    function it_maps_levels_correctly()
    {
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

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertSame('error', $data['runs'][0]['results'][0]['level']);
        $this->assertSame('warning', $data['runs'][0]['results'][1]['level']);
    }

    /** @test */
    function it_produces_empty_run_when_no_issues()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan', true, '', '1s', false, null, 'phpstan', 0, [], false, null, '{"files":{}}'),
        ], '1s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertSame('2.1.0', $data['version']);
        $this->assertCount(1, $data['runs']);
        $this->assertSame([], $data['runs'][0]['results']);
        $this->assertSame('alfil', $data['runs'][0]['tool']['driver']['name']);
    }

    /**
     * @test
     * Mutant L150 SharedCaseRemoval drops `case 'critical':`. The mapLevel()
     * method is private; invoking it via reflection is the only way to force
     * a 'critical' severity because no built-in parser emits that value.
     */
    function it_maps_critical_severity_to_sarif_error_level()
    {
        $formatter = new SarifResultFormatter();
        $method = new \ReflectionMethod(SarifResultFormatter::class, 'mapLevel');
        $method->setAccessible(true);

        $this->assertSame('error', $method->invoke($formatter, 'critical'));
        $this->assertSame('error', $method->invoke($formatter, 'error'));
        $this->assertSame('warning', $method->invoke($formatter, 'warning'));
        $this->assertSame('note', $method->invoke($formatter, 'info'));
        $this->assertSame('none', $method->invoke($formatter, 'unknown'));
    }

    /**
     * @test
     * Kills L46 Continue→break: the first job has an empty stdout; if the loop
     * breaks instead of continuing, the second job's issues are never aggregated.
     */
    function it_keeps_aggregating_after_skipping_a_job_with_empty_stdout()
    {
        $goodStdout = json_encode([
            'files' => ['src/Survives.php' => ['messages' => [['message' => 'kept', 'line' => 7]]]],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('first', false, '', '1s', false, null, 'phpstan', 0, [], false, null, ''),
            new JobResult('second', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $goodStdout),
        ], '2s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertCount(1, $data['runs']);
        $this->assertSame('phpstan', $data['runs'][0]['tool']['driver']['name']);
        $this->assertCount(1, $data['runs'][0]['results']);
        $this->assertSame('kept', $data['runs'][0]['results'][0]['message']['text']);
        $this->assertSame('src/Survives.php', $data['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']);
    }

    /**
     * @test
     * Kills L56 Continue→break: the first job parses to zero issues; if the loop
     * breaks the second job's issues never reach the output.
     */
    function it_keeps_aggregating_after_skipping_a_job_that_parses_to_zero_issues()
    {
        $goodStdout = json_encode([
            'files' => ['src/Later.php' => ['messages' => [['message' => 'late', 'line' => 9]]]],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('empty', true, '', '1s', false, null, 'phpstan', 0, [], false, null, '{"files":{}}'),
            new JobResult('late', false, '', '1s', false, null, 'phpstan', 1, [], false, null, $goodStdout),
        ], '2s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $this->assertCount(1, $data['runs']);
        $this->assertCount(1, $data['runs'][0]['results']);
        $this->assertSame('late', $data['runs'][0]['results'][0]['message']['text']);
    }

    /** @test */
    function rule_entries_include_short_description_matching_rule_id()
    {
        $phpcsStdout = json_encode([
            'files' => ['f.php' => ['messages' => [
                ['message' => 'e', 'line' => 1, 'source' => 'PSR12.Files.EndFileNewline', 'type' => 'ERROR'],
            ]
            ]
            ],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('phpcs', false, '', '1s', false, null, 'phpcs', 1, [], false, null, $phpcsStdout),
        ], '1s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $rule = $data['runs'][0]['tool']['driver']['rules'][0];
        $this->assertSame('PSR12.Files.EndFileNewline', $rule['id']);
        $this->assertSame('PSR12.Files.EndFileNewline', $rule['shortDescription']['text']);
    }

    /** @test */
    function it_includes_column_and_end_line_when_available()
    {
        $psalmStdout = json_encode([
            ['file_name' => 'src/Foo.php', 'line_from' => 10, 'line_to' => 12, 'column_from' => 5, 'type' => 'UndefinedVar', 'message' => 'err', 'severity' => 'error'],
        ]);

        $result = new FlowResult('qa', [
            new JobResult('psalm', false, '', '1s', false, null, 'psalm', 1, [], false, null, $psalmStdout),
        ], '1s');

        $formatter = new SarifResultFormatter();
        $data = json_decode($formatter->format($result), true);

        $region = $data['runs'][0]['results'][0]['locations'][0]['physicalLocation']['region'];
        $this->assertSame(10, $region['startLine']);
        $this->assertSame(12, $region['endLine']);
        $this->assertSame(5, $region['startColumn']);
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

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $this->assertSame(
            'src/errors/SyntaxError.php',
            $data['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']
        );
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

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $this->assertSame(
            $outsidePath,
            $data['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']
        );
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

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $this->assertSame(
            'src/Relative.php',
            $data['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']
        );
    }

    /** @test */
    function properties_block_always_present_with_empty_arrays_when_no_validation()
    {
        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, '', '1s', false, null, 'phpstan', 0, [], false, null, ''),
        ], '1s');

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $this->assertArrayHasKey('properties', $data['runs'][0]);
        $this->assertSame([], $data['runs'][0]['properties']['warnings']);
        $this->assertSame([], $data['runs'][0]['properties']['deprecations']);
    }

    /** @test */
    function properties_block_serializes_deprecations_when_validation_attached()
    {
        $validation = new ValidationResult();
        $validation->addDeprecation(new Deprecation('phpstan-src', 'failFast', 'fail-fast'));

        $result = new FlowResult('qa', [
            new JobResult('phpstan_src', true, '', '1s', false, null, 'phpstan', 0, [], false, null, ''),
        ], '1s');
        $result->setConfigValidation($validation);

        $data = json_decode((new SarifResultFormatter())->format($result), true);

        $properties = $data['runs'][0]['properties'];
        $this->assertCount(1, $properties['deprecations']);
        $this->assertSame('phpstan-src', $properties['deprecations'][0]['job']);
        $this->assertSame('failFast', $properties['deprecations'][0]['oldKey']);
        $this->assertSame('fail-fast', $properties['deprecations'][0]['newKey']);
        $this->assertContains(
            "Deprecated: 'failFast' is renamed to 'fail-fast'. Will be removed in v4.0.",
            $properties['warnings']
        );
    }

    /** @test */
    function output_uses_pretty_printed_json_with_unescaped_unicode_and_slashes()
    {
        // Kills BitwiseOr mutant on the JSON encoding flags at line 92.
        $result = new FlowResult('qa', [
            new JobResult('phpstan', true, '', '1s', false, null, 'phpstan', 0, [], false, null, ''),
        ], '1s');

        $json = (new SarifResultFormatter())->format($result);

        // PRETTY_PRINT: newline + indentation must be present.
        $this->assertStringContainsString("\n", $json);
        $this->assertStringContainsString('    "', $json);
        // UNESCAPED_SLASHES: schema URL is a long path with slashes.
        $this->assertStringContainsString(
            'https://raw.githubusercontent.com/oasis-tcs/sarif-spec',
            $json
        );
        $this->assertStringNotContainsString('https:\\/\\/raw.githubusercontent.com', $json);
    }
}
