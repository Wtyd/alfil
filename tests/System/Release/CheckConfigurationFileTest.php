<?php

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Root configurations are written as alfil.php: since 4.0 the new name wins
 * over the location, so a githooks.php in the root would lose to this
 * repository's own qa/alfil.php and the command would check the wrong file.
 *
 * @group release
 */
class CheckConfigurationFileTest extends ReleaseTestCase
{
    /** @test */
    function it_checks_the_configuration_file_and_return_exit_0()
    {
        $this->configurationFileBuilder->enableV3Mode()->setName('alfil.php')->buildInFileSystem('./', true);
        passthru("$this->alfil conf:check", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('The configuration file has the correct format.', $this->getActualOutput());
    }

    /** @test */
    function it_checks_the_configuration_file_and_show_warning_and_return_exit_0()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->addV3Job('lint', 'phpstan', ['paths' => ['src'], 'invalidOptionTest' => 1])
            ->setName('alfil.php')
            ->buildInFileSystem('./', true);
        passthru("$this->alfil conf:check", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('The configuration file has the correct format.', $this->getActualOutput());
        $this->assertStringContainsString("unknown key 'invalidOptionTest'", $this->getActualOutput());
    }

    /** @test */
    function it_checks_the_configuration_file_and_show_error_and_return_exit_1()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Jobs(['bad_job' => ['type' => 'nonexistent']])
            ->setV3Flows(['qa' => ['jobs' => ['bad_job']]])
            ->setName('alfil.php')
            ->buildInFileSystem('./', true);

        passthru("$this->alfil conf:check", $exitCode);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString("type 'nonexistent' is not a supported tool", $this->getActualOutput());
    }

    /** @test */
    function it_checks_configuration_file_in_custom_path_with_config_flag()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Jobs(['bad_job' => ['type' => 'nonexistent']])
            ->setV3Flows(['qa' => ['jobs' => ['bad_job']]])
            ->setName('alfil.php')
            ->buildInFileSystem('./', true);

        // Create valid config in custom folder
        $this->createDirStructure('custom');

        $this->configurationFileBuilder->enableV3Mode()->setName('alfil.php')->buildInFileSystem('custom', true);

        // Check root config with errors
        passthru("$this->alfil conf:check", $exitCode);
        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString("type 'nonexistent' is not a supported tool", $this->getActualOutput());

        // Check valid config in custom folder
        passthru("$this->alfil conf:check --config=custom/alfil.php", $exitCode);

        $this->assertStringContainsString('The configuration file has the correct format.', $this->getActualOutput());

        $this->deleteDirStructure('custom/');
    }

    /** @test */
    function it_shows_configuration_file_path()
    {
        $this->configurationFileBuilder->enableV3Mode()->setName('alfil.php')->buildInFileSystem('./', true);
        passthru("$this->alfil conf:check", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('Configuration file: alfil.php', $this->getActualOutput());
    }

    /** @test */
    function it_checks_v3_configuration_with_correct_format()
    {
        $this->configurationFileBuilder->enableV3Mode();

        file_put_contents(
            self::TESTS_PATH . '/githooks.php',
            $this->configurationFileBuilder->buildV3Php()
        );

        $configPath = self::TESTS_PATH . '/githooks.php';
        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('correct format', $this->getActualOutput());
    }

    /** @test */
    function it_shows_validation_warnings_for_v3_config_with_bad_path()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'phpstan', 'level' => 0, 'paths' => ['nonexistent_dir']],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('not found', $this->getActualOutput());
        $this->assertStringContainsString('validation warnings', $this->getActualOutput());
    }

    /** @test */
    function it_shows_conditional_execution_in_hooks_table()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Hooks([
                'pre-commit' => [
                    ['flow' => 'qa', 'only-on' => ['main', 'develop']],
                ],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('on: main', $this->getActualOutput());
    }

    // ─── 3.7 · script-type validation and the complete options table ──

    /**
     * 3.7 — a `script` job with no `executable-path` builds an empty command
     * that exits 0, so the flow counted it as passing while running nothing.
     * The type reached no key validator at all (empty ARGUMENT_MAP), which also
     * let it silently accept keys it ignores.
     *
     * @test
     */
    function conf_check_rejects_a_script_job_without_executable_path()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['runner']]])
            ->setV3Jobs(['runner' => ['type' => 'script', 'script' => 'echo hi']]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "script jobs require an 'executable-path' key",
            $this->getActualOutput()
        );
    }

    /**
     * 3.7 — the options table hardcoded seven rows, hiding four declared
     * options — among them a `time-budget` that can fail the flow — from the
     * command whose purpose is to show the effective configuration.
     *
     * @test
     */
    function conf_check_table_lists_every_declared_option()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3GlobalOptions([
                'processes'            => 3,
                'main-branch'          => 'master',
                'fast-branch-fallback' => 'fast',
                'time-budget'          => ['warn-after' => 5, 'fail-after' => 60],
                'history-size'         => 4,
            ])
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true']]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);
        $output = $this->getActualOutput();

        $this->assertSame(0, $exitCode);
        foreach (['main-branch', 'fast-branch-fallback', 'time-budget.warn-after', 'time-budget.fail-after', 'history-size'] as $row) {
            $this->assertStringContainsString($row, $output, "The options table must show '$row'");
        }
    }

    // ─── 3.2 · command rendering / cores conflict warning ─────────────

    /**
     * 3.2 — `conf:check` renders generated commands with an ellipsis when
     * they exceed 80 chars (column width). The `--dry-run` path on `job`
     * still prints the full untruncated command.
     *
     * @test
     */
    function conf_check_truncates_long_commands_to_80_chars()
    {
        $this->configurationFileBuilder->enableV3Mode();
        $longScript = '/bin/echo ' . str_repeat('argument-long-enough ', 5) . 'end';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['long_cmd_job']]])
            ->setV3Jobs([
                'long_cmd_job' => ['type' => 'custom', 'script' => $longScript],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);
        $output = $this->getActualOutput();

        // conf:check renders ellipsis (ASCII `...` or Unicode `…`).
        $this->assertMatchesRegularExpression('/\.{3}|…/u', $output, 'conf:check should truncate long commands');

        passthru("$this->alfil job long_cmd_job --dry-run --config=$configPath 2>&1", $exitCode);
        $dryRunOutput = $this->getActualOutput();
        $this->assertStringContainsString('argument-long-enough argument-long-enough argument-long-enough', $dryRunOutput);
    }

    /**
     * 3.2 — when a phpcs job declares both `cores` and the tool's native
     * `parallel` flag, `conf:check` warns that `'cores' overrides 'parallel'`.
     *
     * @test
     */
    function conf_check_warns_when_cores_conflicts_with_native_flag()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_conflict']]])
            ->setV3Jobs([
                'phpcs_conflict' => [
                    'type'     => 'phpcs',
                    'standard' => 'PSR12',
                    'paths'    => ['src'],
                    'parallel' => 8,
                    'cores'    => 2,
                ],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);
        $output = $this->getActualOutput();

        $this->assertStringContainsString("'cores' overrides 'parallel'", $output);
    }

    /**
     * Without `cores`, the native key goes to the tool as it is written: up to
     * 3.2.0 nothing said that `-1` or `'4'` is not a number of threads.
     *
     * @test
     */
    function conf_check_warns_when_a_native_threads_key_is_not_a_positive_integer()
    {
        $jobs = $expected = [];
        $keys = [
            'phpcs' => 'parallel', 'phpcbf' => 'parallel', 'psalm' => 'threads',
            'parallel-lint' => 'jobs', 'paratest' => 'processes', 'pest' => 'processes',
        ];
        foreach ($keys as $type => $key) {
            foreach (['negative' => -1, 'zero' => 0, 'text' => '4', 'minimum' => 1] as $class => $value) {
                $jobs["$type $class"] = ['type' => $type, 'executable-path' => 'true', $key => $value];
                if ($class !== 'minimum') {
                    $expected[] = "Job '$type $class': '$key' must be a positive integer.";
                }
            }
        }
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => array_keys($jobs)]])
            ->setV3Jobs($jobs);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame($expected, json_decode($this->getActualOutput(), true)['warnings']);
    }

    // ─── 3.4 · FEAT-3 DAG validation (needs cycles, missing target, dup, empty) ─

    /**
     * FEAT-3 — `conf:check` rejects a `needs` cycle and surfaces the offending
     * chain in the literal form `Flow 'qa': 'needs' has a cycle: a -> b -> a.`
     * (see FlowDependencyGraph::build()).
     *
     * @test
     */
    function conf_check_rejects_needs_cycle()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'a', 'needs' => ['b']],
                        ['job' => 'b', 'needs' => ['a']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'a' => ['type' => 'custom', 'script' => 'true'],
                'b' => ['type' => 'custom', 'script' => 'true'],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString("'needs' has a cycle:", $output);
        $this->assertStringContainsString('a -> b -> a', $output);
    }

    /**
     * FEAT-3 — `conf:check` rejects a `needs` target that does not exist as a
     * job declaration in the same flow.
     *
     * @test
     */
    function conf_check_rejects_needs_target_not_in_flow()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'real', 'needs' => ['ghost']],
                    ],
                ],
            ])
            ->setV3Jobs([
                'real' => ['type' => 'custom', 'script' => 'true'],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "'needs' references undefined job 'ghost'",
            $this->getActualOutput()
        );
    }

    /**
     * FEAT-3 — `conf:check` rejects the same job declared twice in the same
     * `jobs` list of a flow.
     *
     * @test
     */
    function conf_check_rejects_duplicate_job_in_flow()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows([
                'qa' => ['jobs' => ['dup', 'dup']],
            ])
            ->setV3Jobs([
                'dup' => ['type' => 'custom', 'script' => 'true'],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "job 'dup' is declared more than once",
            $this->getActualOutput()
        );
    }

    /**
     * FEAT-2 — `conf:check` rejects an unknown `execution` value under
     * `flows.<X>.on.<branch>.execution` and surfaces a `Did you mean 'X'?`
     * suggestion for typos within Levenshtein distance 2 (the same
     * KeySuggestion utility that powers unknown-attribute hints).
     *
     * @test
     */
    function conf_check_suggests_correction_for_execution_value_typo()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'on'   => ['*' => ['execution' => 'fastbranch']],
                    'jobs' => ['noop'],
                ],
            ])
            ->setV3Jobs([
                'noop' => ['type' => 'custom', 'script' => 'true'],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString(
            "'execution' must be one of: full, fast, fast-branch, fast-dirty.",
            $output
        );
        $this->assertStringContainsString(
            "Did you mean 'fast-branch'?",
            $output,
            "did-you-mean suggestion must surface for 'fastbranch' typo (Levenshtein distance 1)"
        );
    }

    /**
     * FEAT-3 — `conf:check` rejects an empty `needs => []` and points the user
     * at `null` (the documented sentinel for cancelling an inherited list).
     *
     * @test
     */
    function conf_check_rejects_empty_needs_array()
    {
        $this->configurationFileBuilder->enableV3Mode()
            ->setV3Flows([
                'qa' => [
                    'jobs' => [
                        ['job' => 'a', 'needs' => []],
                    ],
                ],
            ])
            ->setV3Jobs([
                'a' => ['type' => 'custom', 'script' => 'true'],
            ]);

        $configPath = self::TESTS_PATH . '/githooks.php';
        file_put_contents($configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --config=$configPath 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "'needs' must not be empty. Use null to disable an inherited rule.",
            $this->getActualOutput()
        );
    }
    /**
     * 3.8 — a missing `--config` used to surface PHP's own
     * `require(...): failed to open stream` from `conf:check`, in the text
     * output and in `errors[0]` of the JSON alike, while `flow` and `job`
     * already answered `Configuration file not found: <path>`.
     *
     * Both surfaces are a CLI contract that tooling reads, so the normalised
     * message has to be the one the distributed binary prints — not just the
     * one the sources produce.
     *
     * @test
     */
    function a_missing_config_file_is_reported_with_the_resolved_path()
    {
        $missing = self::TESTS_PATH . '/does-not-exist.php';

        passthru("$this->alfil conf:check --config=$missing 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Configuration file not found:', $this->getActualOutput());
        $this->assertStringContainsString($missing, $this->getActualOutput(), 'the message must name the path it resolved');
        $this->assertStringNotContainsString('failed to open stream', $this->getActualOutput());
    }

    /**
     * Same normalisation on the JSON surface: `errors[0]` carries the message
     * and nothing leaks from PHP's own require().
     *
     * @test
     */
    function a_missing_config_file_is_reported_in_the_json_errors_block()
    {
        $missing = self::TESTS_PATH . '/does-not-exist.php';

        passthru("$this->alfil conf:check --format=json --config=$missing 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'stdout must stay parseable JSON when the config is missing');
        $this->assertFalse($decoded['valid']);
        $this->assertCount(1, $decoded['errors']);
        $this->assertStringStartsWith('Configuration file not found:', $decoded['errors'][0]);
        $this->assertStringEndsWith($missing, $decoded['errors'][0]);
    }

    /**
     * The normalisation is scoped to "the file is not there": a file that
     * exists but cannot be parsed must keep surfacing the real reason, or a
     * syntax error becomes indistinguishable from a wrong path.
     *
     * @test
     */
    function a_config_file_with_a_syntax_error_still_surfaces_the_real_error()
    {
        $broken = self::TESTS_PATH . '/broken.php';
        file_put_contents($broken, $this->configurationFileBuilder->setBody('return [ this is not php;')->buildPhp());

        passthru("$this->alfil conf:check --config=$broken 2>&1", $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('syntax error', $this->getActualOutput());
        $this->assertStringNotContainsString('Configuration file not found', $this->getActualOutput());
    }
}
