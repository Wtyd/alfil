<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release tests for the CI integration layer (3.2 + 3.4):
 *  - GitHub Actions / GitLab CI auto-detection via env vars.
 *  - `::group::` / `::endgroup::` and `::error file=…,line=…::` annotations
 *    parsed from tool output.
 *  - `--no-ci` opt-out.
 *  - HumanIssueFormatter integration with the CI decorator (3.4 fix): when
 *    multi-report turns `structuredFormat` on, the JSON crudo emitted by
 *    tools must be humanised before reaching the per-job error section.
 *
 * @group release
 */
class CIIntegrationReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    /**
     * Each job in a group of its own, that has to be closed however the job ends:
     * if not, it takes in the rest of the log. What each CI and each number of
     * processes is asked here is in factors-reports.md, section 3.
     *
     * @test
     */
    public function github_actions_annotations_are_emitted_when_env_var_is_set(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job', 'fail_with_file_location', 'stuck_job', 'last_job']]])
            ->setV3Jobs([
                'ok_job'                  => ['type' => 'custom', 'script' => 'echo fine'],
                'fail_with_file_location' => [
                    'type'   => 'custom',
                    'script' => 'echo "src/Broken.php:42: Unexpected error" && exit 1',
                ],
                'stuck_job'               => ['type' => 'custom', 'script' => 'echo "src/Stuck.php on line 7" && sleep 5', 'timeout' => 1],
                'last_job'                => ['type' => 'custom', 'script' => 'echo bye'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru(
            "GITHUB_ACTIONS=true $this->alfil flow qa --processes=1 --config=$this->configPath 2>&1",
            $exitCode
        );

        $this->assertSame(1, $exitCode);
        preg_match('/^::group::.*^::endgroup::$/ms', $this->getActualOutput(), $groups);
        // Against the margin there are only the commands for GitHub and what the jobs print.
        $this->assertSame([
            '::group::ok_job',
            'fine',
            '::endgroup::',
            '::group::fail_with_file_location',
            'src/Broken.php:42: Unexpected error',
            '::error file=src/Broken.php,line=42::src/Broken.php:42: Unexpected error',
            '::endgroup::',
            '::group::stuck_job',
            'src/Stuck.php on line 7',
            'Job killed: timeout of 1s exceeded',
            '::error file=src/Stuck.php,line=7::src/Stuck.php on line 7',
            '::endgroup::',
            '::group::last_job',
            'bye',
            '::endgroup::',
        ], array_values(preg_grep('/^\S/', explode("\n", $groups[0] ?? '')) ?: []));
    }

    /** @return array<string, array{0: int}> */
    public function waysOfShowingAJob(): array
    {
        return [
            'one process · as it prints'             => [1],
            'several · at the end, if it has failed' => [2],
        ];
    }

    /**
     * What is left is the text of a run outside CI, but for the runner's block at
     * the top. One job needs the other so that both runs end them in the same order.
     *
     * @test
     * @dataProvider waysOfShowingAJob
     */
    public function ci_annotations_are_suppressed_when_no_ci_flag_is_passed(int $processes): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job', ['job' => 'fail_with_file_location', 'needs' => ['ok_job']]]]])
            ->setV3Jobs([
                'ok_job'                  => ['type' => 'custom', 'script' => 'echo fine'],
                'fail_with_file_location' => [
                    'type'   => 'custom',
                    'script' => 'echo "src/Broken.php:42: Unexpected error" && exit 1',
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $textOf = function (string $environment, string $option = '') use ($processes): string {
            $command = "$this->alfil flow qa $option --processes=$processes --config=$this->configPath";
            $output = (string) shell_exec("env -u GITHUB_ACTIONS -u GITLAB_CI $environment $command 2>&1");
            $plain = (string) preg_replace(['/\e\[[\d;]*m/', '/\d[\d.]*m?s\b/'], ['', 'TIME'], $output);
            return (string) strstr($plain, 'Settings:');
        };
        $outsideCi = $textOf('');

        $this->assertStringContainsString('src/Broken.php:42: Unexpected error', $outsideCi);
        $this->assertSame($outsideCi, $textOf('GITHUB_ACTIONS=true', '--no-ci'));
        $this->assertSame($outsideCi, $textOf('GITLAB_CI=true', '--no-ci'));
    }

    /**
     * 3.4 Fixed — when a structured format is requested via the multi-report
     * route (`--report-codeclimate=PATH` while keeping text on stdout), the
     * tools emit JSON for the file-based formatter and `FlowExecutor::buildResult`
     * must humanise that JSON via `HumanIssueFormatter` before forwarding to
     * `onJobError`. The GitHub Actions decorator (`GITHUB_ACTIONS=true`)
     * receives that humanised body and parses it for `::error file=…,line=…::`
     * annotations.
     *
     * The decisive marker is the literal `[SyntaxError]` tag — that string is
     * the ruleId set by `ParallelLintOutputParser` only when the JSON has
     * been parsed by `HumanIssueFormatter`. The raw parallel-lint JSON uses
     * `"type":"syntaxError"` (camelCase), not `[SyntaxError]`.
     *
     * @test
     */
    public function phar_humanizes_parallel_lint_json_output_in_error_section(): void
    {
        $tests = self::TESTS_PATH;
        $src = "$tests/src-broken";
        @mkdir($src, 0777, true);
        file_put_contents("$src/Broken.php", "<?php\nfunction foo( {\n");

        $reportPath = self::TESTS_PATH . '/humanise-cc.json';
        @unlink($reportPath);

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'lint_src' => [
                    'type'            => 'parallel-lint',
                    'executable-path' => 'vendor/bin/parallel-lint',
                    'paths'           => [$src],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = sprintf(
            'GITHUB_ACTIONS=true %s flow qa --report-codeclimate=%s --config=%s 2>&1',
            $this->alfil,
            $reportPath,
            $this->configPath
        );
        passthru($cmd, $exitCode);
        $output = $this->getActualOutput();

        @unlink($reportPath);

        $this->assertNotSame(0, $exitCode, 'lint_src must fail on the syntax error');
        $this->assertStringContainsString('::error file=', $output, 'GHA annotation must be emitted');
        $this->assertStringContainsString(
            '[SyntaxError]',
            $output,
            'HumanIssueFormatter must render the parser ruleId in the GHA annotation body'
        );
        $this->assertMatchesRegularExpression(
            '/::error file=[^,]+,line=\d+::.*line \d+/',
            $output,
            'GHA annotation body must include the humanised `line N` marker'
        );
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string, 4: string, 5: string}> */
    public function toolsThatWriteTheJsonOfTheReports(): iterable
    {
        $samples = 'tests/fixtures/tool-outputs';
        $phpstan = '{"files":{"src/A.php":{"messages":[{"message":"Bad type.","line":3,"identifier":"return.type"}]}}}';
        $psalm = '[{"file_name":"src/A.php","line_from":3,"message":"Bad type.","type":"InvalidReturn","severity":"error"}]';
        $tools = [
            'php-cs-fixer' => [['dry-run' => true], '--format=gitlab', (string) file_get_contents("$samples/php-cs-fixer/D_gitlab_diff.stdout"), 'src/E.php,line=2', 'class_definition'],
            'pint'         => [['test' => true], '--format=json', (string) file_get_contents("$samples/pint/B_test_json_v.stdout"), 'e.php,line=1', 'array_syntax'],
            'rector'       => [['dry-run' => true], '--output-format=json', (string) file_get_contents("$samples/rector/D_json_changes_and_error.stdout"), 'src/F.php,line=7', 'LongArrayToShortArrayRector'],
            'phpstan'      => [[], '--error-format=json', $phpstan, 'src/A.php,line=3', 'return.type'],
            'psalm'        => [[], '--output-format=json', $psalm, 'src/A.php,line=3', 'InvalidReturn'],
        ];
        foreach ($tools as $type => $tool) {
            foreach (['flow qa --processes=1', 'flow qa --processes=2', 'job tool'] as $command) {
                yield "$type, $command" => array_merge([$type], $tool, [$command]);
            }
        }
    }

    /**
     * 4.2 — A report makes the tool write JSON, and that JSON reached the console:
     * with one process as it came, and with several if the tool also said
     * something on stderr. Neither gave GitHub the annotations of the PR. The
     * executable writes the JSON only when it is asked for it, as the tools do.
     *
     * @test
     * @dataProvider toolsThatWriteTheJsonOfTheReports
     *
     * @param array<string, mixed> $options
     */
    public function phar_shows_and_annotates_the_issues_of_a_job_that_writes_json_for_a_report(
        string $type,
        array $options,
        string $jsonOption,
        string $json,
        string $firstIssueAt,
        string $itsRule,
        string $command
    ): void {
        $executable = self::TESTS_PATH . '/tool';
        file_put_contents("$executable.json", str_replace('__CWD__', (string) getcwd(), $json));
        file_put_contents($executable, "#!/bin/sh\necho 'Loaded config default.' >&2\n"
            . "case \" \$* \" in *' $jsonOption '*) cat '" . realpath("$executable.json") . "';; *) echo 'its own text';; esac\nexit 2\n");
        chmod($executable, 0755);
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['tool', 'other']]])
            ->setV3Jobs([
                'tool'  => $options + ['type' => $type, 'executable-path' => realpath($executable), 'paths' => [self::TESTS_PATH . '/src']],
                'other' => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $report = self::TESTS_PATH . '/qa.sarif';

        exec("GITHUB_ACTIONS=true $this->alfil $command --report-sarif=$report --config=$this->configPath 2>/dev/null", $lines, $exitCode);

        $output = (string) preg_replace('/\x1b\[[0-9;]*m/', '', implode("\n", $lines));
        $this->assertSame(1, $exitCode, $output);
        $this->assertDoesNotMatchRegularExpression('/^\s*(?:│ )?[\[{]/mu', $output, 'The JSON of the report is on the console');
        $this->assertMatchesRegularExpression('/^\s*(?:│ )?  line \d+(?::\d+)?  .+  \[' . preg_quote($itsRule, '/') . '\]$/mu', $output);
        $annotations = array_values(preg_grep('/^::error /', $lines) ?: []);
        $this->assertStringStartsWith("::error file=$firstIssueAt::", $annotations[0] ?? '', $output);
        $this->assertStringEndsWith("  [$itsRule]", $annotations[0] ?? '');
        $results = json_decode((string) file_get_contents($report), true)['runs'][0]['results'] ?? [];
        $this->assertCount(count($results), $annotations, 'One annotation for each issue of the report');
    }

    /**
     * 4.0 — GitLab CI collapsible sections are named after alfil
     * (`alfil_job_N`, `alfil_summary`). `GITHUB_ACTIONS` is unset for the
     * run because the detector checks it first, and the release pipeline
     * itself runs on GitHub Actions.
     *
     * GitLab does not admit one inside another. `stuck_job` starts the first and
     * ends the last: the others come and go meanwhile.
     *
     * @test
     */
    public function gitlab_ci_sections_are_named_after_alfil(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['stuck_job', 'ok_job', 'ko_job']]])
            ->setV3Jobs([
                'stuck_job' => ['type' => 'custom', 'script' => 'echo "src/Stuck.php on line 7" && sleep 5', 'timeout' => 1],
                'ok_job'    => ['type' => 'custom', 'script' => 'true'],
                'ko_job'    => ['type' => 'custom', 'script' => 'echo "src/Broken.php:42: Unexpected error" && exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("env -u GITHUB_ACTIONS GITLAB_CI=true $this->alfil flow qa --processes=4 --config=$this->configPath 2>&1", $exitCode);

        $afterTheSettings = preg_replace('/\A.*?\nSettings:\n(?:  [\w-]+ += [^\n]*\n)+/s', '', $this->getActualOutput());
        $ids = $sections = [];
        $outside = preg_replace_callback(
            '/\e\[0Ksection_start:\d+:(\w+)\[collapsed=(\w+)\]\r\e\[0K(\w+)\n((?:(?!section_start).)*?)\e\[0Ksection_end:\d+:\1\r\e\[0K\n/s',
            static function (array $section) use (&$ids, &$sections): string {
                $ids[] = $section[1];
                $said = preg_grep('/^(?!Results)\S/', explode("\n", $section[4])) ?: [];
                $sections[$section[3]] = [$section[2] === 'true' ? 'folded' : 'open', array_values($said)];
                return '';
            },
            (string) $afterTheSettings
        );
        ksort($sections);

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $outside, 'It is in no section, or in one that crosses another');
        $this->assertSame(['alfil_job_1', 'alfil_job_2', 'alfil_job_3', 'alfil_summary'], $ids);
        $this->assertSame([
            'Summary'   => ['open', []],
            'ko_job'    => ['open', ['src/Broken.php:42: Unexpected error']],
            'ok_job'    => ['folded', []],
            'stuck_job' => ['open', ['src/Stuck.php on line 7', 'Job killed: timeout of 1s exceeded']],
        ], $sections);
    }
}
