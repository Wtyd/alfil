<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — phpcpd, php-cs-fixer, pint and rector feed the Code Climate and SARIF
 * reports. phpcpd is the one the test can run everywhere: it ships in vendor/.
 *
 * @group release
 */
class CodeQualityReportsReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_reports_the_duplicated_code_phpcpd_finds(): void
    {
        $block = "    public function compute(array \$items): int\n    {\n        \$total = 0;\n"
            . "        foreach (\$items as \$item) {\n            if (\$item > 10) {\n                \$total += \$item * 2;\n"
            . "            } elseif (\$item > 5) {\n                \$total += \$item + 3;\n            } else {\n"
            . "                \$total -= \$item;\n            }\n        }\n        return \$total * 3 + 7;\n    }\n";
        foreach (['First', 'Second'] as $class) {
            file_put_contents(self::TESTS_PATH . "/src/$class.php", "<?php\n\nclass $class\n{\n$block}\n");
        }
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_src']]])
            ->setV3Jobs(['phpcpd_src' => [
                'type'            => 'phpcpd',
                'executable-path' => getcwd() . '/vendor/bin/phpcpd',
                'min-lines'       => 5,
                'min-tokens'      => 20,
                'paths'           => [self::TESTS_PATH . '/src'],
            ]
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            '%s flow qa --format=codeclimate --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $issues = json_decode($output, true);
        $this->assertIsArray($issues, $output);
        $this->assertCount(2, $issues, $output);
        $this->assertSame('DuplicatedCode', $issues[0]['check_name']);
        $this->assertNotSame($issues[0]['fingerprint'], $issues[1]['fingerprint']);
    }

    /**
     * The name of a duplicated file in latin-1, as it is in many old projects. One
     * byte emptied both reports. An executable prints it: not every disk admits
     * such a file.
     *
     * @test
     */
    public function phar_keeps_the_issues_when_a_file_name_is_not_utf8(): void
    {
        $clones = self::TESTS_PATH . '/clones.txt';
        file_put_contents($clones, "  - src/B.php:2-33 (31 lines)\n    src/Espa\xf1a.php:2-33\n");
        $executable = self::TESTS_PATH . '/phpcpd';
        file_put_contents($executable, "#!/bin/sh\ncat '" . realpath($clones) . "'\nexit 1\n");
        chmod($executable, 0755);
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_src']]])
            ->setV3Jobs(['phpcpd_src' => [
                'type' => 'phpcpd', 'executable-path' => realpath($executable), 'paths' => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $sarif = self::TESTS_PATH . '/qa.sarif';
        $output = (string) shell_exec("$this->alfil flow qa --format=codeclimate --report-sarif=$sarif --config='$config' 2>/dev/null");

        $this->assertCount(2, (array) json_decode($output, true), $output);
        $report = (string) file_get_contents($sarif);
        $this->assertCount(2, json_decode($report, true)['runs'][0]['results'] ?? [], $report);
    }

    /**
     * FEAT-47 · phpcpd-next installs the same `vendor/bin/phpcpd` but follows the
     * size of each clone with tags and a score. The parser read none of those
     * heads, so each clone lost its first position and most were dropped. The
     * executable replays a real phpcpd-next 2.0.1 report (it needs PHP 8.4):
     * 4 clones, 2 of them acknowledged, with `--verbose` code in between.
     *
     * @test
     */
    public function phar_reports_the_clones_phpcpd_next_finds_and_demotes_the_acknowledged(): void
    {
        $fixture = getcwd() . '/tests/fixtures/tool-outputs/phpcpd-next/C_acknowledged_partial_verbose.stdout';
        $executable = self::TESTS_PATH . '/phpcpd-next';
        file_put_contents($executable, "#!/bin/sh\ncat " . escapeshellarg($fixture) . "\nexit 1\n");
        chmod($executable, 0755);
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_src']]])
            ->setV3Jobs(['phpcpd_src' => [
                'type'            => 'phpcpd',
                'executable-path' => realpath($executable),
                'acknowledged'    => '.phpcpd-acknowledged',
                'paths'           => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());
        $run = function (string $format) use ($config): string {
            return (string) shell_exec(sprintf('%s flow qa --format=%s --config=%s 2>/dev/null', $this->alfil, $format, escapeshellarg($config)));
        };

        $issues = json_decode($codeclimate = $run('codeclimate'), true);
        $sarif = json_decode($run('sarif'), true);

        $this->assertIsArray($issues, $codeclimate);
        $this->assertSame(
            ['info' => 6, 'minor' => 4],
            array_count_values(array_column($issues, 'severity')),
            'One issue per position; the acknowledged clones are info'
        );
        $this->assertStringEndsWith('Demoted: acknowledged.', $issues[0]['description']);
        $this->assertIsArray($sarif);
        $this->assertSame('https://github.com/phpcpd-next/phpcpd', $sarif['runs'][0]['tool']['driver']['informationUri']);
        $this->assertSame(
            ['note' => 6, 'warning' => 4],
            array_count_values(array_column($sarif['runs'][0]['results'], 'level'))
        );
    }

    /**
     * These tools write for people unless they are asked for a report. Each
     * executable replays a real one, and only if it gets the option of its tool:
     * without it, or without the parser of the tool, its issues are missing.
     *
     * @test
     */
    public function phar_asks_each_tool_for_its_report_and_gives_every_issue_in_it(): void
    {
        $spacing = 'Squiz.ControlStructures.ControlSignature.SpaceAfter';
        $undefined = ['UndefinedVariable', 'src/E.php', 13];
        $tools = [
            'phpstan'       => ['--error-format=json', [['return.type', 'src/E.php', 10], ['variable.undefined', 'src/E.php', 13]]],
            'phpcs'         => ['--report=json', [["{$spacing}Keyword", 'src/E.php', 9], ["{$spacing}CloseParenthesis", 'src/E.php', 9]]],
            'phpmd'         => ['json', [['ShortClassName', 'src/E.php', 5], $undefined]],
            'psalm'         => ['--output-format=json', [['InvalidReturnStatement', 'src/E.php', 10], $undefined]],
            'parallel-lint' => ['--json', [['SyntaxError', 'src/G.php', 5], ['SyntaxError', 'src/H.php', 3]]],
            'rector'        => [
                '--output-format=json',
                [['LongArrayToShortArrayRector', 'src/F.php', 7], ['LongArrayToShortArrayRector', 'src/F.php', 13], ['RectorError', 'src/G.php', 3]],
            ],
        ];
        $root = (string) getcwd();
        $jobs = [];
        foreach ($tools as $tool => [$option]) {
            $sample = $tool === 'rector' ? 'D_json_changes_and_error' : 'F_json_errors';
            $report = self::TESTS_PATH . "/$tool.json";
            $printed = (string) file_get_contents("tests/fixtures/tool-outputs/$tool/$sample.stdout");
            file_put_contents($report, str_replace('__CWD__', $root, $printed));
            $executable = self::TESTS_PATH . "/$tool";
            file_put_contents($executable, "#!/bin/sh\ncase \" \$* \" in *' $option '*) cat '$root/$report';; esac\nexit 1\n");
            chmod($executable, 0755);
            $jobs[$tool] = ['type' => $tool, 'executable-path' => "$root/$executable", 'paths' => [self::TESTS_PATH . '/src']];
        }
        $jobs['rector']['dry-run'] = true;
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3GlobalOptions(['processes' => 1, 'fail-fast' => false])
            ->setV3Flows(['qa' => ['jobs' => array_keys($jobs)]])
            ->setV3Jobs($jobs);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $sarif = self::TESTS_PATH . '/qa.sarif';
        $output = (string) shell_exec("$this->alfil flow qa --format=codeclimate --report-sarif=$sarif --config=$config 2>/dev/null");

        $inSarif = [];
        foreach (json_decode((string) file_get_contents($sarif), true)['runs'] as $run) {
            foreach ($run['results'] as $result) {
                $place = $result['locations'][0]['physicalLocation'];
                $inSarif[$run['tool']['driver']['name']][] = [$result['ruleId'], $place['artifactLocation']['uri'], $place['region']['startLine']];
            }
        }
        $inCodeClimate = array_map(static function (array $issue): array {
            return [$issue['check_name'], $issue['location']['path'], $issue['location']['lines']['begin']];
        }, json_decode($output, true));
        $expected = array_combine(array_keys($tools), array_column($tools, 1));
        $this->assertSame($expected, $inSarif);
        $this->assertSame(array_merge(...array_values($expected)), $inCodeClimate);
    }

    /**
     * `'diff' => true` reached php-cs-fixer as `--show-diff`, which version 3
     * does not have: the job died on the option and reported nothing. The
     * executable refuses it with the same words and otherwise replays a real
     * php-cs-fixer 3.95 report (`--format=gitlab --diff`, 6 rules broken).
     *
     * @test
     */
    public function phar_asks_php_cs_fixer_for_the_diff_and_reports_the_rules_it_breaks(): void
    {
        $report = self::TESTS_PATH . '/php-cs-fixer-report.json';
        file_put_contents($report, str_replace(
            '__CWD__',
            (string) getcwd(),
            (string) file_get_contents('tests/fixtures/tool-outputs/php-cs-fixer/D_gitlab_diff.stdout')
        ));
        $executable = self::TESTS_PATH . '/php-cs-fixer';
        $arguments = (string) realpath(self::TESTS_PATH) . '/php-cs-fixer-arguments';
        file_put_contents($executable, "#!/bin/sh\n"
            . 'echo "$*" > ' . escapeshellarg($arguments) . "\n"
            . 'case " $* " in *" --show-diff "*) echo \'The "--show-diff" option does not exist.\' >&2; exit 1;; esac' . "\n"
            . 'cat ' . escapeshellarg((string) realpath($report)) . "\nexit 8\n");
        chmod($executable, 0755);
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['fixer_src']]])
            ->setV3Jobs(['fixer_src' => [
                'type'            => 'php-cs-fixer',
                'executable-path' => realpath($executable),
                'dry-run'         => true,
                'diff'            => true,
                'paths'           => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            '%s flow qa --format=codeclimate --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $this->assertStringContainsString(' --diff ', ' ' . trim((string) file_get_contents($arguments)) . ' ');
        $issues = json_decode($output, true);
        $this->assertIsArray($issues, $output);
        $this->assertCount(6, $issues, $output);
        $this->assertSame(['src/E.php', 2], [$issues[0]['location']['path'], $issues[0]['location']['lines']['begin']]);
    }

    /** @return array<string, array{0: string}> */
    public function whoRunsPint(): array
    {
        return [
            'an AI agent' => ['CLAUDECODE=1'],
            'anyone else' => ['env -u CLAUDECODE'],
        ];
    }

    /**
     * Pint has a report of its own for the AI agents, and it was the only one
     * Alfil read: in a terminal or in CI the reports came out empty. The
     * executable replays the two of Pint 1.33, and the rules only with `-v`, as
     * it does.
     *
     * @test
     * @dataProvider whoRunsPint
     */
    public function phar_reports_the_rules_pint_finds_broken_whoever_runs_it(string $environment): void
    {
        $samples = getcwd() . '/tests/fixtures/tool-outputs/pint';
        $executable = self::TESTS_PATH . '/pint';
        file_put_contents($executable, "#!/bin/sh\n"
            . "[ -n \"\$CLAUDECODE\" ] && { cat '$samples/A_test_json.stdout'; exit 1; }\n"
            . "case \" \$* \" in *' --format=json'*' -v '*) cat '$samples/B_test_json_v.stdout';;"
            . " *) echo '{\"files\":[{\"name\":\"e.php\"}]}';; esac\nexit 1\n");
        chmod($executable, 0755);
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['pint_src']]])
            ->setV3Jobs(['pint_src' => [
                'type'            => 'pint',
                'executable-path' => realpath($executable),
                'test'            => true,
                'paths'           => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec("$environment $this->alfil flow qa --format=codeclimate --config='$config' 2>/dev/null");

        $issues = json_decode($output, true);
        $this->assertIsArray($issues, $output);
        $this->assertCount(9, $issues, $output);
        $this->assertSame(
            ['array_syntax', 'e.php', 1],
            [$issues[0]['check_name'], $issues[0]['location']['path'], $issues[0]['location']['lines']['begin']]
        );
    }

    /**
     * A fixer that applies its fixes adds nothing to the report: what it
     * prints is what it has just fixed. Alfil asks it for no report in that
     * mode, but with a `format` written by hand in the job the tool printed
     * one and its entries came out as issues to fix.
     *
     * @test
     */
    public function phar_keeps_what_a_fixer_has_just_fixed_out_of_the_report(): void
    {
        $executable = self::TESTS_PATH . '/php-cs-fixer';
        $report = getcwd() . '/tests/fixtures/tool-outputs/php-cs-fixer/D_gitlab_diff.stdout';
        file_put_contents($executable, "#!/bin/sh\ncat " . escapeshellarg($report) . "\nexit 0\n");
        chmod($executable, 0755);
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['fixer_src']]])
            ->setV3Jobs(['fixer_src' => [
                'type'            => 'php-cs-fixer',
                'executable-path' => realpath($executable),
                'format'          => 'gitlab',
                'paths'           => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            '%s flow qa --format=codeclimate --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $this->assertSame([], json_decode($output, true), $output);
    }
}
