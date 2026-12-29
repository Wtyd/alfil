<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

/**
 * FEAT-20 — `conf:check --format=json`. Asserts the structured payload and that
 * the text path is unaffected (AC-006 lives in CheckConfigurationFileCommandTest).
 */
class CheckConfigurationFileJsonTest extends SystemTestCase
{
    private string $configPath;

    private int $lastExit = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
    }

    /**
     * Run the command capturing stdout and decoding it as JSON. PendingCommand
     * re-echoes its captured output, so an outer buffer collects the payload.
     *
     * @return array<string, mixed>
     */
    private function runJsonCommand(string $command): array
    {
        ob_start();
        $this->lastExit = $this->artisan($command)->run();
        $output = trim((string) ob_get_clean());

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, "Expected a JSON object on stdout, got:\n$output");

        return $decoded;
    }

    /**
     * @test
     * Default lookup that falls back to the pre-4.0 name: the run works and the
     * payload carries the structured config-file-rename deprecation.
     */
    public function it_reports_the_githooks_php_fallback_as_a_deprecation()
    {
        $this->configurationFileBuilder->enableV3Mode()->setName('githooks.php')->buildInFileSystem();

        $payload = $this->runJsonCommand('conf:check --format=json');

        $this->assertSame(0, $this->lastExit);
        $this->assertTrue($payload['valid']);
        $this->assertStringEndsWith('githooks.php', $payload['file']['path']);
        $this->assertSame([[
            'job' => '',
            'oldKey' => 'githooks.php',
            'newKey' => 'alfil.php',
            'removalVersion' => '5.0',
            'kind' => 'config-file-rename',
        ]
        ], $payload['deprecations']);
    }

    /**
     * @test
     * 4.1: `.alfil/alfil.php` is read before the file of the root, and the
     * file it leaves unread is named among the warnings.
     */
    public function it_reads_the_configuration_of_the_alfil_directory_first()
    {
        $this->configurationFileBuilder->enableV3Mode()->setName('alfil.php')->buildInFileSystem();
        mkdir($this->path . '/.alfil');
        copy($this->path . '/alfil.php', $this->path . '/.alfil/alfil.php');

        $payload = $this->runJsonCommand('conf:check --format=json');

        $this->assertSame(0, $this->lastExit);
        $this->assertStringEndsWith('/.alfil/alfil.php', $payload['file']['path']);
        $this->assertSame(
            [[], ["'alfil.php' is ignored: '.alfil/alfil.php' takes precedence. Remove it or merge it into '.alfil/alfil.php'."]],
            [$payload['deprecations'], $payload['warnings']]
        );
    }

    /** @test The 4.0 name: no deprecation. */
    public function it_reads_alfil_php_without_deprecations()
    {
        $this->configurationFileBuilder->enableV3Mode()->setName('alfil.php')->buildInFileSystem();

        $payload = $this->runJsonCommand('conf:check --format=json');

        $this->assertSame(0, $this->lastExit);
        $this->assertStringEndsWith('alfil.php', $payload['file']['path']);
        $this->assertSame([], $payload['deprecations']);
    }

    /** @test AC-001 */
    public function it_emits_parseable_json_for_a_valid_v3_config()
    {
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(0, $this->lastExit);
        $this->assertSame(2, $payload['version']);
        $this->assertTrue($payload['valid']);
        $this->assertArrayNotHasKey('legacy', $payload);
        $this->assertSame([], $payload['errors']);
        $this->assertNotEmpty($payload['jobs']);
        $this->assertSame('ok', $payload['jobs'][0]['status']);
        // No ANSI escapes nor table glyphs leaked into the payload.
        $this->assertArrayHasKey('options', $payload);
        $this->assertArrayHasKey('hooks', $payload);
        $this->assertArrayHasKey('flows', $payload);
        // The `options` object exposes the full execution-option set with a stable
        // shape — the two budgets are serialised symmetrically (null when unset),
        // so a consumer never has to guess whether a key is simply absent.
        foreach (
            ['processes', 'failFast', 'mainBranch', 'fastBranchFallback', 'executablePrefix',
                'reports', 'timeBudget', 'memoryBudget', 'allocator', 'stats', 'historySize', 'mergeFiles'
            ] as $key
        ) {
            $this->assertArrayHasKey($key, $payload['options'], "options must expose '$key'");
        }
        $this->assertNull($payload['options']['timeBudget']);
        $this->assertNull($payload['options']['memoryBudget']);
    }

    /** @test The budgets serialise symmetrically as objects when both are configured */
    public function it_serialises_both_budgets_as_objects_when_set()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'time-budget' => ['warn-after' => 10, 'fail-after' => 20],
                'memory-budget' => ['warn-above' => 256, 'fail-above' => 512],
            ])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(['warnAfter' => 10, 'failAfter' => 20], $payload['options']['timeBudget']);
        $this->assertArrayHasKey('warnAbove', $payload['options']['memoryBudget']);
        $this->assertArrayHasKey('failAbove', $payload['options']['memoryBudget']);
    }

    /**
     * `reports` is a map of format => path. An empty PHP array encodes as `[]`,
     * so a consumer that unmarshals the field into a map breaks on exactly the
     * configs that declare no reports. The shape must not depend on the content.
     *
     * @test
     */
    public function it_serialises_an_empty_reports_map_as_an_object()
    {
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();

        ob_start();
        $this->artisan("conf:check --format=json --config=$this->configPath")->run();
        $raw = trim((string) ob_get_clean());

        $this->assertStringContainsString('"reports": {}', $raw);
        $this->assertStringNotContainsString('"reports": []', $raw);
    }

    /** @test */
    public function it_lists_the_hooks_the_flows_and_the_jobs_of_the_file()
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks([
                'pre-commit' => [
                    [
                        'flow'          => 'qa',
                        'only-on'       => ['main', 'release/*'],
                        'exclude-on'    => ['release/old'],
                        'only-files'    => ['src/**'],
                        'exclude-files' => ['src/Generated/**'],
                    ],
                    'lint',
                ],
                'pre-push'   => ['docs'],
            ])
            ->setV3Flows([
                'qa'   => ['jobs' => ['lint', ['job' => 'tests', 'needs' => ['lint']]]],
                'docs' => ['jobs' => ['lint']],
                'ci'   => ['flows' => ['qa', 'docs']],
            ])
            ->addV3Job('lint', 'custom', ['script' => 'true'])
            ->addV3Job('loose', 'no-such-tool')
            ->addV3Job('tests', 'phpunit', ['executable-path' => 'no-such-phpunit'])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $noConditions = ['onlyOn' => [], 'excludeOn' => [], 'onlyFiles' => [], 'excludeFiles' => []];
        $this->assertSame([
            [
                'event'   => 'pre-commit',
                'targets' => [
                    [
                        'target'       => 'qa',
                        'onlyOn'       => ['main', 'release/*'],
                        'excludeOn'    => ['release/old'],
                        'onlyFiles'    => ['src/**'],
                        'excludeFiles' => ['src/Generated/**'],
                    ],
                    ['target' => 'lint'] + $noConditions,
                ],
            ],
            ['event' => 'pre-push', 'targets' => [['target' => 'docs'] + $noConditions]],
        ], $payload['hooks']);
        $this->assertSame([
            ['name' => 'qa', 'meta' => false, 'jobs' => ['lint', 'tests'], 'flows' => []],
            ['name' => 'docs', 'meta' => false, 'jobs' => ['lint'], 'flows' => []],
            ['name' => 'ci', 'meta' => true, 'jobs' => [], 'flows' => ['qa', 'docs']],
        ], $payload['flows']);
        $this->assertSame([
            [
                'name'    => 'loose',
                'command' => '',
                'status'  => 'error',
                'issues'  => ["Job 'loose': type 'no-such-tool' is not a supported tool."],
            ],
            ['name' => 'lint', 'command' => 'true', 'status' => 'ok', 'issues' => []],
            [
                'name'    => 'tests',
                'command' => 'no-such-phpunit',
                'status'  => 'warning',
                'issues'  => ["executable 'no-such-phpunit' not found"],
            ],
        ], $payload['jobs']);
    }

    /**
     * A job the parser rejects is the most broken entry in the file, yet it was
     * the only one missing from `jobs[]` — so the documented recipe
     * `jq '.jobs[] | select(.status != "ok")'` reported nothing wrong with it.
     *
     * @test
     */
    public function it_lists_rejected_jobs_with_error_status()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'good'     => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
                'bad_type' => ['type' => 'inventado', 'paths' => ['src']],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['good', 'bad_type']]])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(1, $this->lastExit);
        $this->assertFalse($payload['valid']);

        $byName = [];
        foreach ($payload['jobs'] as $job) {
            $byName[$job['name']] = $job;
        }

        $this->assertArrayHasKey('bad_type', $byName, 'A rejected job must still be listed in jobs[]');
        $this->assertSame('error', $byName['bad_type']['status']);
        $this->assertStringContainsString('is not a supported tool', implode(' ', $byName['bad_type']['issues']));
        $this->assertSame('ok', $byName['good']['status']);
    }

    /** @test AC-002 — errors are structured and the exit code matches text mode (1) */
    public function it_reports_errors_structured_and_exits_nonzero()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['reports' => ['xml' => 'reports/qa.xml']])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(1, $this->lastExit);
        $this->assertFalse($payload['valid']);
        $this->assertNotEmpty($payload['errors']);
        $this->assertStringContainsString("invalid format 'xml'", implode(' ', $payload['errors']));
    }

    /**
     * @test
     * Each format adds up the errors on its own, and a report path is checked
     * by the command and not by the parser: once for `flows.options` and once
     * for each flow with options.
     *
     * @dataProvider configurationsAndTheirErrors
     */
    public function both_formats_give_the_same_verdict(array $config, array $errors, string $lastLine)
    {
        $locked = self::TESTS_PATH . '/locked.sarif';
        touch($locked);
        chmod($locked, 0444);
        if (is_writable($locked)) {
            $this->markTestSkipped('root is not stopped by chmod');
        }
        $this->configurationFileBuilder->setV3Config($config)->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");
        ob_start();
        $textExit = $this->artisan("conf:check --config=$this->configPath")->run();
        $text = (string) ob_get_clean();

        $exit = $errors === [] ? 0 : 1;
        $this->assertSame([$errors === [], $errors, $exit], [$payload['valid'], $payload['errors'], $this->lastExit]);
        preg_match_all('/^❌ (.+)$/m', $text, $said);
        preg_match_all('/^The configuration (?:file has the|format is) correct.+$/m', $text, $closing);
        $this->assertSame([$errors, $lastLine, $exit], [$said[1], implode('', $closing[0]), $textExit]);
    }

    /** tests/Unit/Output/Inspection/factors.md, C2 */
    public function configurationsAndTheirErrors(): array
    {
        $noop = ['type' => 'custom', 'script' => 'true'];
        $locked = self::TESTS_PATH . '/locked.sarif';
        $correct = 'The configuration file has the correct format.';

        return [
            'nothing to say' => [
                ['flows' => ['qa' => ['jobs' => ['a']]], 'jobs' => ['a' => $noop]],
                [],
                $correct,
            ],
            'only a warning, about a key' => [
                ['flows' => ['qa' => ['jobs' => ['a']]], 'jobs' => ['a' => $noop + ['pahts' => ['src']]]],
                [],
                $correct,
            ],
            'only a warning, about the command of a job' => [
                [
                    'flows' => ['qa' => ['jobs' => ['a']]],
                    'jobs'  => ['a' => ['type' => 'phpcs', 'executable-path' => 'no-such-phpcs', 'paths' => ['src']]],
                ],
                [],
                'The configuration format is correct, but some jobs have validation warnings (see Status column).',
            ],
            'an error of the parser' => [
                [
                    'flows' => ['qa' => ['jobs' => [['job' => 'a', 'needs' => ['b']], ['job' => 'b', 'needs' => ['a']]]]],
                    'jobs'  => ['a' => $noop, 'b' => $noop],
                ],
                ["Flow 'qa': 'needs' has a cycle: a -> b -> a."],
                '',
            ],
            'an error in every part of the file' => [
                [
                    'hooks' => ['pre-commit' => ['gone']],
                    'flows' => [
                        'options' => ['processes' => 0, 'reports' => ['sarif' => $locked]],
                        'qa'      => ['jobs' => [['job' => 'a', 'needs' => ['a']]]],
                    ],
                    'jobs'  => ['a' => $noop, 'b' => ['type' => 'no-such-tool']],
                ],
                [
                    "'processes' must be a positive integer.",
                    "Job 'b': type 'no-such-tool' is not a supported tool.",
                    "Flow 'qa': 'needs' has a cycle: a -> a.",
                    "Hook 'pre-commit' references 'gone' which is not a defined flow or job.",
                    "flows.options.reports.sarif: '$locked' is not writable.",
                ],
                '',
            ],
            'a report of flows.options that cannot be written' => [
                [
                    'flows' => ['options' => ['reports' => ['sarif' => $locked]], 'qa' => ['jobs' => ['a']]],
                    'jobs'  => ['a' => $noop],
                ],
                ["flows.options.reports.sarif: '$locked' is not writable."],
                '',
            ],
            'a report of one flow that cannot be written' => [
                [
                    'flows' => ['qa' => ['options' => ['reports' => ['sarif' => $locked]], 'jobs' => ['a']]],
                    'jobs'  => ['a' => $noop],
                ],
                ["flows.qa.options.reports.sarif: '$locked' is not writable."],
                '',
            ],
        ];
    }

    /**
     * @test
     * An error in a part of the file the command does not use is still an error
     * of the file: nothing runs.
     *
     * @dataProvider errorsAwayFromWhatRuns
     */
    public function what_the_parser_rejects_no_command_runs(array $broken, array $errors)
    {
        $witness = self::TESTS_PATH . '/ran';
        $valid = $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['pre-push' => ['qa']])
            ->addV3Flow('qa', ['lint'])
            ->addV3Flow('more', ['lint'])
            ->addV3Job('lint', 'custom', ['script' => "echo ran >> $witness"])
            ->buildV3Array();
        $this->configurationFileBuilder->setV3Config(array_replace_recursive($valid, $broken))->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");
        $exitCodes = ['conf:check' => $this->lastExit];
        ob_start();
        foreach (['flow qa', 'flows qa more', 'job lint', 'hook:run pre-push'] as $command) {
            $exitCodes[$command] = $this->artisan("$command --config=$this->configPath")->run();
        }
        ob_end_clean();

        $runs = $errors === [];
        $this->assertSame($errors, $payload['errors']);
        $this->assertSame(array_fill_keys(array_keys($exitCodes), $runs ? 0 : 1), $exitCodes);
        $this->assertSame($runs ? str_repeat("ran\n", 4) : '', (string) @file_get_contents($witness));
    }

    /** tests/Unit/Output/Inspection/factors.md, C3 */
    public function errorsAwayFromWhatRuns(): array
    {
        $other = ['type' => 'custom', 'script' => 'true'];

        return [
            'nothing wrong'                 => [[], []],
            'another flow, with a cycle'    => [
                [
                    'flows' => ['release' => ['jobs' => [['job' => 'a', 'needs' => ['b']], ['job' => 'b', 'needs' => ['a']]]]],
                    'jobs'  => ['a' => $other, 'b' => $other],
                ],
                ["Flow 'release': 'needs' has a cycle: a -> b -> a."],
            ],
            'a job no flow has'             => [
                ['jobs' => ['loose' => ['type' => 'no-such-tool']]],
                ["Job 'loose': type 'no-such-tool' is not a supported tool."],
            ],
            'a hook that points at nothing' => [
                ['hooks' => ['pre-commit' => ['no-such-flow']]],
                ["Hook 'pre-commit' references 'no-such-flow' which is not a defined flow or job."],
            ],
        ];
    }

    /** @test A job with validation issues is reported as a warning without flipping the exit code */
    public function it_reports_job_warnings_without_failing()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['reports' => ['sarif' => getcwd() . '/' . self::TESTS_PATH . '/missing-dir/qa.sarif']])
            ->buildInFileSystem();
        @rmdir(getcwd() . '/' . self::TESTS_PATH . '/missing-dir');

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(0, $this->lastExit);
        $this->assertTrue($payload['valid']);
        $this->assertNotEmpty($payload['warnings']);
    }

    /** @test A v2 (Options/Tools) configuration is rejected with the 4.0 message, not parsed */
    public function it_rejects_a_v2_config_with_the_migration_message()
    {
        file_put_contents(
            $this->configPath,
            $this->configurationFileBuilder
                ->withoutDefaults()
                ->addRootKey('Options', ['execution' => 'full'])
                ->addRootKey('Tools', ['phpstan'])
                ->buildPhp()
        );

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(1, $this->lastExit);
        $this->assertSame(2, $payload['version']);
        $this->assertFalse($payload['valid']);
        $this->assertArrayNotHasKey('jobs', $payload);
        $this->assertSame([
            "v2 configuration format (Options/Tools) is not supported since 4.0: $this->configPath. "
            . "Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading.",
        ], $payload['errors']);
    }

    /** @test AC-005 — invalid format warns and falls back to text (tables, not JSON) */
    public function invalid_format_falls_back_to_text_output()
    {
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();

        $this->artisan("conf:check --format=csv --config=$this->configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('Configuration file:');
    }

    /**
     * @test
     * BUG-32: same CLI message as the text path lands in `errors[0]`; no
     * `require(` leaks into the payload and the exit code stays 1.
     */
    public function it_reports_a_missing_config_file_as_a_cli_error_in_the_payload()
    {
        $missing = getcwd() . '/' . self::TESTS_PATH . '/no-such-config.php';

        $payload = $this->runJsonCommand("conf:check --format=json --config=$missing");

        $this->assertSame(1, $this->lastExit);
        $this->assertFalse($payload['valid']);
        $this->assertSame(["Configuration file not found: $missing"], $payload['errors']);
    }

    /**
     * @test
     * A job's command is free text. Written as a console message, `\<TODO\>`
     * lost its backslashes — an illegal escape inside a JSON string — and
     * `<info>` its tags: stdout was not the document the formatter built.
     */
    public function it_keeps_a_command_that_reads_like_console_markup_intact()
    {
        $script = "grep -rE '\\<TODO\\>' <info>src</info>";
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('qa', ['todo'])
            ->addV3Job('todo', 'custom', ['script' => $script])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame($script, $payload['jobs'][0]['command']);
    }

    /**
     * @test
     * Suggesting a known key for an unknown one measures the distance between
     * the two, and before PHP 8.0 that function refuses a string over 255 bytes
     * with a warning: on the PHP 7.4 build such a key failed the whole
     * configuration with `levenshtein(): Argument string(s) too long`.
     */
    public function it_reports_an_unknown_key_of_any_length_as_a_warning()
    {
        $key = str_repeat('k', 300);
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions([$key => 1])
            ->addV3Flow('qa', ['noop'])
            ->addV3Job('noop', 'custom', ['script' => 'true', $key => 1])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(0, $this->lastExit);
        $this->assertSame([], $payload['errors']);
        $this->assertSame(
            ["Unknown option '$key'. It will be ignored.", "Job 'noop': unknown key '$key' for type 'custom'."],
            $payload['warnings']
        );
    }

    /** @test The error payload is written the same way: the path is free text too. */
    public function it_keeps_an_error_message_that_reads_like_console_markup_intact()
    {
        $missing = getcwd() . '/' . self::TESTS_PATH . '/<info>no-such</info>.php';

        $payload = $this->runJsonCommand("conf:check --format=json --config=$missing");

        $this->assertSame(["Configuration file not found: $missing"], $payload['errors']);
    }

    /** @test `-q` silences messages; the payload is what the command was run for. */
    public function it_writes_the_payload_on_a_quiet_run()
    {
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();

        try {
            $payload = $this->runJsonCommand("conf:check --format=json -q --config=$this->configPath");
        } finally {
            $this->forgetQuietVerbosity();
        }

        $this->assertTrue($payload['valid']);
    }

    /**
     * Symfony exports `-q` to the process environment (`SHELL_VERBOSITY`), where
     * it would silence every command the tests run afterwards.
     */
    private function forgetQuietVerbosity(): void
    {
        putenv('SHELL_VERBOSITY');
        unset($_ENV['SHELL_VERBOSITY'], $_SERVER['SHELL_VERBOSITY']);
    }

    /**
     * @test
     * BUG-33: a typo in a pest job's `runner` used to pass conf:check without a
     * word while the job silently ran the binary runner. Like every other
     * JobConfiguration validation warning it lands in the top-level
     * `warnings[]` (per-job `issues` come from ConfigurationChecker, e.g.
     * a missing executable) and the config stays valid.
     */
    public function it_flags_an_unknown_pest_runner_as_a_warning_with_a_suggestion()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['tests']]])
            ->setV3Jobs(['tests' => ['type' => 'pest', 'runner' => 'artizan']])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(0, $this->lastExit, 'an unknown runner is a warning, not an error');
        $this->assertTrue($payload['valid']);
        $this->assertContains(
            "Job 'tests': unknown value 'artizan' for 'runner' (valid: binary, artisan); falling back to 'binary'. Did you mean 'artisan'?",
            $payload['warnings']
        );
        $this->assertSame('tests', $payload['jobs'][0]['name']);
    }

    /**
     * @test
     * The reproduction of the report: the flow's prefix is also written in the
     * job's script, so the run would carry it twice. Factor table:
     * tests/Unit/Configuration/factors-repeated-prefix.md.
     */
    public function it_warns_when_a_job_already_starts_with_the_prefix_of_its_flow()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => [
                'options' => ['executable-prefix' => './php-executable'],
                'jobs'    => ['composer_validate'],
            ]
            ])
            ->setV3Jobs(['composer_validate' => ['type' => 'custom', 'script' => './php-executable composer.phar validate']])
            ->buildInFileSystem();

        $payload = $this->runJsonCommand("conf:check --format=json --config=$this->configPath");

        $this->assertSame(0, $this->lastExit, 'a repeated prefix is a warning, not an error');
        $this->assertTrue($payload['valid']);
        $this->assertContains(
            "Job 'composer_validate': its command already starts with './php-executable', the executable prefix of"
            . " flow 'qa', which adds it again. Remove it from the job, or set 'executable-prefix' => '' in it.",
            $payload['warnings']
        );
    }
}
