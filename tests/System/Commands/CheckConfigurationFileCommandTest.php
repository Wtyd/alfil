<?php

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

class CheckConfigurationFileCommandTest extends SystemTestCase
{
    /** @test Without --config the file is looked up in the project root (then qa/). */
    function it_finds_the_configuration_file_without_config_flag()
    {
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();

        $this->artisan('conf:check')
            ->assertExitCode(0)
            ->containsStringInOutput('Configuration file: ' . self::TESTS_PATH . '/githooks.php')
            ->expectsOutput('The configuration file has the correct format.');
    }

    /** @test */
    function it_not_founds_configuration_file()
    {
        $this->artisan('conf:check')
            ->assertExitCode(1)
            ->notContainsStringInOutput('Configuration file:')
            ->containsStringInOutput(
                'Configuration file not found. Expected alfil.php in .alfil/, in the project root or in qa/ '
                . '(or pass --config=PATH).'
            );
    }

    /** @test A v2 (Options/Tools) file is not parsed: one error pointing at 3.8, exit 1. */
    function it_rejects_a_v2_configuration_file()
    {
        $configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addRootKey('Options', ['execution' => 'full'])
            ->addRootKey('Tools', ['phpstan'])
            ->buildInFileSystem();

        $this->artisan('conf:check')
            ->assertExitCode(1)
            ->notContainsStringInOutput('Configuration file:')
            ->containsStringInOutput("v2 configuration format (Options/Tools) is not supported since 4.0: $configPath. "
                . "Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading.");
    }

    /** @test */
    function it_shows_correct_format_for_valid_v3_config()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration file has the correct format.');
    }

    /** @test */
    function it_shows_validation_warnings_for_v3_config_with_bad_path()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'phpstan_src' => [
                    'type' => 'phpstan',
                    'level' => 0,
                    'paths' => ['nonexistent_directory'],
                ],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration format is correct, but some jobs have validation warnings (see Status column).');
    }

    /** @test */
    function it_handles_v3_config_with_long_commands_without_error()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'phpcpd_all' => [
                    'type' => 'phpcpd',
                    // Without it, the row would depend on what is in vendor/bin.
                    'executable-path' => 'php tools/phpcpd',
                    'paths' => ['./'],
                    'exclude' => [
                        'vendor', 'tools', 'config', 'qa', 'bootstrap',
                        'database', 'storage', 'tests', 'resources',
                        'public', 'node_modules', 'docker',
                    ],
                ],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_all']]])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(
                ['Job', 'Command', 'Status'],
                [
                    [
                        'phpcpd_all',
                        'php tools/phpcpd --exclude vendor --exclude tools --exclude config --exclude ...',
                        '✔',
                    ],
                ]
            )
            ->expectsOutput('The configuration file has the correct format.');
    }

    /** @test A relative --config resolves against the project root, not the default lookup. */
    function it_check_the_config_file_pass_as_argument()
    {
        // valid file in custom path
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem('custom/path');

        // file with errors in root path
        $this->configurationFileBuilder
            ->setV3Jobs(['bad_job' => ['type' => 'nonexistent']])
            ->setV3Flows(['qa' => ['jobs' => ['bad_job']]])
            ->buildInFileSystem();

        $this->artisan("conf:check --config custom/path/githooks.php")
            ->assertExitCode(0)
            ->containsStringInOutput('Configuration file: ' . self::TESTS_PATH . '/custom/path/githooks.php')
            ->expectsOutput('The configuration file has the correct format.')
            ->notContainsStringInOutput("type 'nonexistent' is not a supported tool");
    }

    /** @test */
    function shows_errors_summary_when_v3_config_has_invalid_option_type()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'executable-prefix' => 123,
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("'executable-prefix' must be a string");
    }

    /** @test */
    function displays_hook_conditions_in_hooks_table()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([
                'pre-commit' => [
                    [
                        'flow' => 'qa',
                        'only-on' => ['main'],
                        'exclude-on' => ['wip'],
                        'only-files' => ['src/'],
                        'exclude-files' => ['tests/'],
                    ],
                ],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(
                ['Hook Event', 'Targets'],
                [['pre-commit', 'qa [on: main; exclude-on: wip; files: src/; exclude: tests/]']]
            );
    }

    /** @test */
    function shows_executable_prefix_row_when_options_include_it()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'executable-prefix' => 'php7.4',
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(
                ['Option', 'Value'],
                [
                    ['processes', '1'],
                    ['fail-fast', 'false'],
                    ['executable-prefix', 'php7.4'],
                ]
            );
    }

    /**
     * The text table hardcoded 7 rows, so four declared options were invisible
     * in the very command whose job is to show your effective configuration —
     * including a `time-budget` that can fail the flow. The JSON payload
     * exposes the full set; the table must not disagree with it.
     *
     * @test
     */
    function shows_every_declared_option_in_the_table()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'processes' => 3,
                'fail-fast' => true,
                'main-branch' => 'master',
                'fast-branch-fallback' => 'fast',
                'time-budget' => ['warn-after' => 5, 'fail-after' => 60],
                'history-size' => 4,
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(
                ['Option', 'Value'],
                [
                    ['processes', '3'],
                    ['fail-fast', 'true'],
                    ['main-branch', 'master'],
                    ['fast-branch-fallback', 'fast'],
                    ['time-budget.warn-after', '5s'],
                    ['time-budget.fail-after', '60s'],
                    ['history-size', '4'],
                ]
            );
    }

    /** @test Options left undeclared stay out of the table — it reports the config, not the defaults */
    function omits_undeclared_optional_rows_from_the_table()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['processes' => 1, 'fail-fast' => false])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(['Option', 'Value'], [['processes', '1'], ['fail-fast', 'false']]);
    }

    /** @test */
    function tells_a_meta_flow_from_a_flow_in_the_flows_table()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Jobs(['lint' => ['type' => 'custom', 'script' => 'true'], 'docs' => ['type' => 'custom', 'script' => 'true']])
            ->setV3Flows([
                'qa'  => ['jobs' => ['lint', 'docs']],
                'web' => ['jobs' => ['docs']],
                'ci'  => ['flows' => ['qa', 'web']],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(['Flow', 'Jobs / Flows'], [['qa', 'lint, docs'], ['web', 'docs'], ['ci (meta)', '→ qa, web']]);
    }

    /** @test */
    function check_does_not_crash_when_phpmd_rules_file_path_is_missing()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'phpmd_src' => [
                    'type' => 'phpmd',
                    'executable-path' => 'php tools/phpmd',
                    'paths' => ['src'],
                    'rules' => 'qa/nonexistent-ruleset.xml',
                ],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['phpmd_src']]])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsTable(
                ['Job', 'Command', 'Status'],
                [
                    [
                        'phpmd_src',
                        'php tools/phpmd src ansi qa/nonexistent-ruleset.xml',
                        "rules file 'qa/nonexistent-ruleset.xml' not found",
                    ],
                ]
            )
            ->expectsOutput('The configuration format is correct, but some jobs have validation warnings (see Status column).');
    }

    /** @test */
    function rejects_v3_config_with_invalid_report_format()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'reports' => ['xml' => 'reports/qa.xml'],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("invalid format 'xml'");
    }

    /** @test */
    function rejects_v3_config_when_report_path_is_not_a_string()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'reports' => ['sarif' => 123],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->containsStringInOutput("'reports.sarif' must be a non-empty string path");
    }

    /** @test */
    function warns_when_reports_target_directory_does_not_exist()
    {
        $missingDir = getcwd() . '/' . self::TESTS_PATH . '/missing-reports-dir';
        @rmdir($missingDir);

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'reports' => ['sarif' => $missingDir . '/qa.sarif'],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->containsStringInOutput('does not exist; it will be created on run');
    }

    /** @test */
    function accepts_v3_config_with_valid_reports_section()
    {
        $reportDir = getcwd() . '/' . self::TESTS_PATH;

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'fail-fast' => false,
                'processes' => 1,
                'reports' => [
                    'sarif' => $reportDir . '/qa.sarif',
                    'junit' => $reportDir . '/junit.xml',
                ],
            ])
            ->buildInFileSystem();

        $configPath = $reportDir . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration file has the correct format.');
    }

    // Meta-flow shape errors must propagate exit code 1.
    //
    // Decision table — adversarial classes of an invalid v3.3 flows section:
    //   A. nesting               (meta-flow → meta-flow)
    //   B. mixed declaration     (single flow declares both 'jobs' and 'flows')
    //   C. dangling reference    (meta-flow → non-existent flow)
    //   D. namespace collision   (same name used for a job and a flow)
    //
    // Contract: each adversary must produce the matching error text AND exit 1
    // — the error must NOT be silently downgraded to a warning that lets CI pass.
    // Regression test for QA-VAL bugs V33-008..011.

    public function metaFlowShapeAdversariesProvider(): array
    {
        $jobs = [
            'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
        ];

        return [
            'A. meta-flow nesting' => [
                'flows' => [
                    'qa'    => ['jobs' => ['lint']],
                    'inner' => ['flows' => ['qa']],
                    'outer' => ['flows' => ['inner']],
                ],
                'jobs' => $jobs,
                'expectedError' => "meta-flow 'outer' references 'inner' which is also a meta-flow",
            ],
            'B. flow declares both jobs and flows' => [
                'flows' => [
                    'qa'     => ['jobs' => ['lint']],
                    'broken' => ['jobs' => ['lint'], 'flows' => ['qa']],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'broken' declares both 'jobs' and 'flows'",
            ],
            'C. meta-flow references unknown flow' => [
                'flows' => [
                    'qa'    => ['jobs' => ['lint']],
                    'ghost' => ['flows' => ['qa', 'noexiste']],
                ],
                'jobs' => $jobs,
                'expectedError' => "meta-flow 'ghost' references unknown flow 'noexiste'",
            ],
            'D. name used as both job and flow' => [
                'flows' => [
                    'qa' => ['jobs' => ['lint']],
                ],
                'jobs' => [
                    'qa'   => ['type' => 'parallel-lint', 'paths' => ['src']],
                    'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
                ],
                'expectedError' => "name 'qa' is declared as both job and flow",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider metaFlowShapeAdversariesProvider
     */
    function rejects_v3_config_with_invalid_meta_flow_shape(array $flows, array $jobs, string $expectedError)
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows($flows)
            ->setV3Jobs($jobs)
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->expectsOutput('The configuration file has some errors')
            ->containsStringInOutput($expectedError);
    }

    // FEAT-1 — flow-entry admission rules (only-files / exclude-files).
    //
    // Decision table — invalid declarations the parser must reject with exit 1:
    //   A. empty only-files       (must point the user to `null`)
    //   B. empty exclude-files
    //   C. duplicate pattern in only-files
    //   D. missing `job` key in object entry

    public function flowEntryAdmissionAdversariesProvider(): array
    {
        $jobs = [
            'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
        ];

        return [
            'A. empty only-files' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'only-files' => []]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' job ref 'lint': 'only-files' must not be empty. Use null to disable an inherited rule.",
            ],
            'B. empty exclude-files' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'exclude-files' => []]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' job ref 'lint': 'exclude-files' must not be empty. Use null to disable an inherited rule.",
            ],
            'C. duplicate pattern in only-files' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'only-files' => ['src/**', 'src/**']]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' job ref 'lint': 'only-files' contains duplicate pattern 'src/**'.",
            ],
            'D. object entry without job key' => [
                'flows' => [
                    'qa' => ['jobs' => [['only-files' => ['src/**']]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa': job ref must have a 'job' key with a string value.",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider flowEntryAdmissionAdversariesProvider
     */
    function rejects_v3_config_with_invalid_flow_entry_admission_rules(array $flows, array $jobs, string $expectedError)
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows($flows)
            ->setV3Jobs($jobs)
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->expectsOutput('The configuration file has some errors')
            ->containsStringInOutput($expectedError);
    }

    /** @test */
    function accepts_v3_config_with_valid_flow_entry_admission_rules()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
            ])
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'lint', 'only-files' => ['src/**', 'composer.json']],
                    ],
                ],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration file has the correct format.');
    }

    // FEAT-2 — `on => [branch_pattern => attrs]` per flow.
    //
    // Decision table — invalid declarations the parser must reject with exit 1:
    //   A. `on` declared but not an array (e.g. raw string)
    //   B. attrs of a pattern is not an object
    //   C. unsupported execution mode value (e.g. 'turbo')
    //   D. empty pattern key

    public function flowOnAdversariesProvider(): array
    {
        $jobs = [
            'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
        ];

        return [
            'A. on is not an array' => [
                'flows' => [
                    'qa' => [
                        'on'   => 'master',
                        'jobs' => ['lint'],
                    ],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa': 'on' must be an array of branch patterns.",
            ],
            'B. pattern attrs is a scalar' => [
                'flows' => [
                    'qa' => [
                        'on'   => ['master' => 'full'],
                        'jobs' => ['lint'],
                    ],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' on rule for 'master': attributes must be an object.",
            ],
            'C. unsupported execution mode' => [
                'flows' => [
                    'qa' => [
                        'on'   => ['master' => ['execution' => 'turbo']],
                        'jobs' => ['lint'],
                    ],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' on rule for 'master': 'execution' must be one of: full, fast, fast-branch, fast-dirty.",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider flowOnAdversariesProvider
     */
    function rejects_v3_config_with_invalid_on_block(array $flows, array $jobs, string $expectedError)
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows($flows)
            ->setV3Jobs($jobs)
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->expectsOutput('The configuration file has some errors')
            ->containsStringInOutput($expectedError);
    }

    /** @test */
    function accepts_v3_config_with_valid_on_block_having_catch_all()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
            ])
            ->setV3Hooks([])
            ->setV3Flows([
                'ci' => [
                    'on' => [
                        'master' => ['execution' => 'full'],
                        '*'      => ['execution' => 'fast-branch'],
                    ],
                    'jobs' => ['lint'],
                ],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration file has the correct format.');
    }

    /** @test */
    function warns_when_on_lacks_catch_all_but_still_exits_zero()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Jobs([
                'lint' => ['type' => 'parallel-lint', 'paths' => ['src']],
            ])
            ->setV3Hooks([])
            ->setV3Flows([
                'ci' => [
                    'on'   => ['master' => ['execution' => 'full']],
                    'jobs' => ['lint'],
                ],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->containsStringInOutput("'on' has no catch-all '*' pattern");
    }

    // FEAT-3 — `needs` per flow entry.
    //
    // Decision table — invalid declarations the parser must reject with exit 1:
    //   A. self-loop (cycle of length 1)
    //   B. cycle of length 2 (A → B → A)
    //   C. needs references undefined job
    //   D. same job declared twice in the `jobs` list
    //   E. empty `needs` list (points the user at `null`)

    public function flowNeedsAdversariesProvider(): array
    {
        $jobs = [
            'lint'  => ['type' => 'parallel-lint', 'paths' => ['src']],
            'other' => ['type' => 'parallel-lint', 'paths' => ['src']],
        ];

        return [
            'A. self-loop (cycle n=1)' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'needs' => ['lint']]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa': 'needs' has a cycle: lint -> lint.",
            ],
            'B. cycle of length 2' => [
                'flows' => [
                    'qa' => ['jobs' => [
                        ['job' => 'lint',  'needs' => ['other']],
                        ['job' => 'other', 'needs' => ['lint']],
                    ]
                    ],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa': 'needs' has a cycle: lint -> other -> lint.",
            ],
            'C. needs references undefined job' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'needs' => ['ghost']]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' job ref 'lint': 'needs' references undefined job 'ghost'.",
            ],
            'D. duplicate job in jobs list' => [
                'flows' => [
                    'qa' => ['jobs' => ['lint', ['job' => 'lint', 'needs' => ['other']]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa': job 'lint' is declared more than once.",
            ],
            'E. empty needs list' => [
                'flows' => [
                    'qa' => ['jobs' => [['job' => 'lint', 'needs' => []]]],
                ],
                'jobs' => $jobs,
                'expectedError' => "Flow 'qa' job ref 'lint': 'needs' must not be empty. Use null to disable an inherited rule.",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider flowNeedsAdversariesProvider
     */
    function rejects_v3_config_with_invalid_needs(array $flows, array $jobs, string $expectedError)
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows($flows)
            ->setV3Jobs($jobs)
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(1)
            ->expectsOutput('The configuration file has some errors')
            ->containsStringInOutput($expectedError);
    }

    /** @test */
    function accepts_v3_config_with_valid_needs_dag()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Jobs([
                'compile' => ['type' => 'parallel-lint', 'paths' => ['src']],
                'lint'    => ['type' => 'parallel-lint', 'paths' => ['src']],
                'app'     => ['type' => 'parallel-lint', 'paths' => ['src']],
            ])
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        'compile',
                        ['job' => 'lint', 'needs' => ['compile']],
                        ['job' => 'app',  'needs' => ['compile', 'lint']],
                    ],
                ],
            ])
            ->buildInFileSystem();

        $configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->artisan("conf:check --config=$configPath")
            ->assertExitCode(0)
            ->expectsOutput('The configuration file has the correct format.');
    }

    /**
     * @test
     * BUG-32: a missing `--config` file is reported by the CLI, not by PHP's
     * `require(...): failed to open stream` warning.
     */
    function reports_a_missing_config_file_with_its_path_instead_of_the_raw_require_error()
    {
        $missing = getcwd() . '/' . self::TESTS_PATH . '/no-such-config.php';

        // Printer echoes straight to stdout (with ANSI colours), so the
        // message is captured with an output buffer, not with expectsOutput().
        ob_start();
        $exitCode = $this->artisan("conf:check --config=$missing")->run();
        $output = (string) ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("Configuration file not found: $missing", $output);
        $this->assertStringNotContainsString('require(', $output);
    }
}
