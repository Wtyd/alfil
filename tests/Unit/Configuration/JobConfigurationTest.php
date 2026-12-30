<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Support\AssertWarningsTrait;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Jobs\JobRegistry;

class JobConfigurationTest extends UnitTestCase
{
    use AssertWarningsTrait;

    /** @test */
    public function it_parses_a_valid_job()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'config' => 'qa/phpstan.neon',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertEquals('phpstan_src', $job->getName());
        $this->assertEquals('phpstan', $job->getType());
        $this->assertEquals(['src'], $job->getPaths());
        $this->assertArrayHasKey('config', $job->getConfig());
        $this->assertArrayNotHasKey('type', $job->getConfig());
    }

    /** @test */
    public function it_parses_a_custom_job()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('lint_js', [
            'type'   => 'custom',
            'script' => 'npm run lint',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertEquals('custom', $job->getType());
    }

    /** @test */
    public function it_parses_a_pest_job_with_runner_and_flags()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('pest_suite', [
            'type'     => 'pest',
            'runner'   => 'artisan',
            'parallel' => true,
            'coverage' => true,
            'min'      => 90,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings());
        $this->assertNotNull($job);
        $this->assertEquals('pest', $job->getType());
    }

    /** @test */
    public function it_warns_on_unknown_key_for_a_pest_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('pest_suite', [
            'type'      => 'pest',
            'inventado' => true,
        ], $result, new JobRegistry());

        $this->assertStringContainsString('inventado', implode("\n", $result->getWarnings()));
    }

    /** @test */
    public function it_parses_a_pint_job_with_config_and_test_mode()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('pint_app', [
            'type'   => 'pint',
            'config' => 'pint.json',
            'test'   => true,
            'paths'  => ['app', 'tests'],
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings());
        $this->assertNotNull($job);
        $this->assertEquals('pint', $job->getType());
    }

    /**
     * @test
     *
     * `--preset` is one of Pint's own options (laravel, psr12, symfony, empty)
     * and the usual reason to reach for a `pint.json` at all. Leaving it
     * unmapped made a perfectly valid key read as a typo.
     */
    public function it_parses_a_pint_job_with_a_preset()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('pint_app', [
            'type'   => 'pint',
            'preset' => 'psr12',
            'paths'  => ['app'],
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings(), implode(' | ', $result->getWarnings()));
        $this->assertNotNull($job);
    }

    /**
     * @test
     *
     * An empty list is not "analyse everything": the command comes out without
     * a single path and the tool answers with a usage error, so the job fails
     * at run time on a configuration `conf:check` had just called valid.
     */
    public function it_warns_when_a_paths_list_is_empty()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('lint', [
            'type'  => 'parallel-lint',
            'paths' => [],
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertWarningEquals(
            "Job 'lint': key 'paths' is an empty list; the tool will run without any path.",
            $result
        );
    }

    /** @test */
    public function it_warns_on_unknown_key_for_a_pint_job()
    {
        // `dirty` is Pint's own flag, deliberately not mapped: file selection
        // belongs to GitHooks (fast mode), so it must warn like any unknown key.
        $result = new ValidationResult();
        JobConfiguration::fromArray('pint_app', [
            'type'  => 'pint',
            'dirty' => true,
        ], $result, new JobRegistry());

        $this->assertStringContainsString('dirty', implode("\n", $result->getWarnings()));
    }

    /** @test */
    public function it_reports_error_when_type_is_missing()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('bad_job', ['paths' => ['src']], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertTrue($result->hasErrors());
        $this->assertStringContainsString("missing the required 'type'", $result->getErrors()[0]);
    }

    /** @test */
    public function it_reports_error_for_unsupported_type()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('bad_job', ['type' => 'nonexistent'], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertTrue($result->hasErrors());
        $this->assertStringContainsString('not a supported tool', $result->getErrors()[0]);
    }

    /** @test */
    public function it_reports_error_when_type_is_not_a_string()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('bad_job', ['type' => 7], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertSame(["Job 'bad_job': 'type' must be a string."], $result->getErrors());
    }

    /** @test */
    public function it_reports_error_for_custom_without_script()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('bad_custom', ['type' => 'custom'], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertTrue($result->hasErrors());
        $this->assertStringContainsString("'script' or 'executable-path' key", $result->getErrors()[0]);
    }

    /** @test */
    public function it_warns_when_value_arg_is_not_string_or_int()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type' => 'phpstan',
            'config' => ['should', 'be', 'string'],
        ], $result, new JobRegistry());

        $warnings = $result->getWarnings();
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('config', $warnings[0]);
    }

    /** @test */
    public function it_warns_when_boolean_arg_is_not_bool()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type' => 'phpstan',
            'no-progress' => 'yes',
        ], $result, new JobRegistry());

        $warnings = $result->getWarnings();
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('no-progress', $warnings[0]);
    }

    /** @test */
    public function it_warns_when_paths_is_not_array()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type' => 'phpcs',
            'paths' => 'src',
        ], $result, new JobRegistry());

        $warnings = $result->getWarnings();
        $found = false;
        foreach ($warnings as $w) {
            if (strpos($w, 'paths') !== false && strpos($w, 'array') !== false) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'Expected warning about paths not being an array');
    }

    /**
     * @test
     * flipped to `||` would warn for valid array values. Exact-string match on
     * an integer input plus the "no warning" test below cover both sides.
     */
    public function it_warns_with_exact_message_when_csv_arg_is_integer()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type'   => 'phpcs',
            'ignore' => 123,
        ], $result, new JobRegistry());

        $this->assertWarningEquals("Job 'test': key 'ignore' expects an array or string.", $result);
    }

    /**
     * @test
     * @dataProvider argumentsOfTheWrongKind
     *
     * @param mixed $value
     */
    public function it_says_which_kind_of_value_an_argument_expects(string $type, string $key, $value, string $expected)
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', ['type' => $type, $key => $value], $result, new JobRegistry());

        $this->assertSame([], $result->getErrors());
        $this->assertSame(["Job 'test': key '$key' expects $expected."], $result->getWarnings());
    }

    /** @return array<string, array{string, string, mixed, string}> */
    public function argumentsOfTheWrongKind(): array
    {
        return [
            'value'     => ['phpstan', 'config', ['phpstan.neon'], 'a string or integer'],
            'key_value' => ['phpcpd', 'min-lines', 5.5, 'a string or integer'],
            'boolean'   => ['phpstan', 'no-progress', 'yes', 'a boolean value'],
            'repeat'    => ['parallel-lint', 'exclude', 'vendor', 'an array'],
        ];
    }

    /** @test */
    public function it_does_not_warn_when_csv_arg_is_a_valid_array()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type'   => 'phpcs',
            'ignore' => ['vendor', 'tools'],
        ], $result, new JobRegistry());

        $this->assertEmpty(array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, "'ignore'") !== false;
        }));
    }

    /** @test */
    public function it_does_not_warn_when_csv_arg_is_a_valid_string()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type'   => 'phpcs',
            'ignore' => 'vendor,tools',
        ], $result, new JobRegistry());

        $this->assertEmpty(array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, "'ignore'") !== false;
        }));
    }

    /** @test */
    public function it_does_not_warn_for_valid_typed_arguments()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', [
            'type' => 'phpstan',
            'config' => 'phpstan.neon',
            'level' => 8,
            'no-progress' => true,
            'paths' => ['src'],
        ], $result, new JobRegistry());

        $this->assertEmpty($result->getWarnings());
        $this->assertFalse($result->hasErrors());
    }

    /**
     * BUG-33 — `runner` on a `pest` job. PestJob consumes the key in its
     * constructor and anything other than 'artisan' silently selects the
     * binary runner, so a typo went unnoticed by conf:check.
     *
     * | runner            | warning                                              |
     * |-------------------|------------------------------------------------------|
     * | absent            | none                                                 |
     * | 'binary'          | none                                                 |
     * | 'artisan'         | none                                                 |
     * | near-miss typo    | unknown value + did-you-mean                         |
     * | unrelated string  | unknown value, no suggestion                         |
     * | non-string        | unknown value (plus the generic type warning)        |
     *
     * @test
     * @dataProvider pestRunnerCases
     *
     * @param array<string, mixed> $config
     * @param string[] $expectedWarnings
     */
    public function pest_runner_value_is_validated_with_a_warning_and_a_suggestion(array $config, array $expectedWarnings)
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('tests', ['type' => 'pest'] + $config, $result, new JobRegistry());

        $this->assertNotNull($job, 'an unknown runner is a warning, not an error');
        $this->assertSame([], $result->getErrors());
        $this->assertSame($expectedWarnings, $result->getWarnings());
    }

    /** @return array<string, array{array<string, mixed>, string[]}> */
    public function pestRunnerCases(): array
    {
        return [
            'runner absent'              => [[], []],
            'runner = binary'            => [['runner' => 'binary'], []],
            'runner = artisan'           => [['runner' => 'artisan'], []],
            'near-miss typo (artizan)'   => [
                ['runner' => 'artizan'],
                ["Job 'tests': unknown value 'artizan' for 'runner' (valid: binary, artisan); falling back to 'binary'. Did you mean 'artisan'?"],
            ],
            'unrelated string (phpunit)' => [
                ['runner' => 'phpunit'],
                ["Job 'tests': unknown value 'phpunit' for 'runner' (valid: binary, artisan); falling back to 'binary'."],
            ],
            'non-string (true)'          => [
                ['runner' => true],
                [
                    "Job 'tests': key 'runner' expects a string or integer.",
                    "Job 'tests': unknown value '1' for 'runner' (valid: binary, artisan); falling back to 'binary'.",
                ],
            ],
        ];
    }

    /**
     * @test
     * unknown keys on tool-typed jobs (non-custom) must iterate the config.
     * Emptying the loop would silently accept arbitrary typos.
     */
    public function it_warns_about_unknown_keys_for_tool_typed_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type'         => 'phpstan',
            'paths'        => ['src'],
            'unknown_foo'  => 'x',
            'another_bad'  => 42,
        ], $result, new JobRegistry());

        $this->assertWarningEquals("Job 'phpstan_src': unknown key 'unknown_foo' for type 'phpstan'.", $result);
        $this->assertWarningEquals("Job 'phpstan_src': unknown key 'another_bad' for type 'phpstan'.", $result);
    }

    /** @test The phpcpd-next keys are known to type phpcpd. */
    public function it_accepts_the_phpcpd_next_keys_on_phpcpd_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcpd_app', [
            'type'         => 'phpcpd',
            'paths'        => ['app'],
            'acknowledged' => '.phpcpd-acknowledged',
            'preset'       => 'laravel',
        ], $result, new JobRegistry());

        $this->assertSame([], $result->getWarnings());
        $this->assertSame([], $result->getErrors());
    }

    /** @test */
    public function it_warns_when_custom_job_has_unknown_keys()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('audit', [
            'type' => 'custom',
            'script' => 'echo ok',
            'inventado' => true,
            'otra clave' => 'valor',
        ], $result, new JobRegistry());

        $this->assertCount(2, $result->getWarnings());
        $this->assertStringContainsString('inventado', $result->getWarnings()[0]);
        $this->assertStringContainsString('otra clave', $result->getWarnings()[1]);
    }

    /** @test */
    public function it_accepts_the_re_stage_key_for_custom_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('formateo', [
            'type'     => 'custom',
            'script'   => 'vendor/bin/pint',
            're-stage' => true,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings());
    }

    /** @test */
    public function it_warns_with_suggestion_on_re_stage_typo_for_custom_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('formateo', [
            'type'    => 'custom',
            'script'  => 'vendor/bin/pint',
            'restage' => true,
        ], $result, new JobRegistry());

        $this->assertCount(1, $result->getWarnings());
        $this->assertStringContainsString("unknown key 'restage'", $result->getWarnings()[0]);
        $this->assertStringContainsString("Did you mean 're-stage'?", $result->getWarnings()[0]);
    }

    /**
     * Factor table — key validation per `type`. `script` was the only supported
     * type reaching no validator at all (its empty ARGUMENT_MAP short-circuits
     * validateArguments), so a job with no `executable-path` built an empty
     * command, passed conf:check as `ok` and was counted as a passing job while
     * running nothing. Keys it does not understand (`script`, `re-stage`) were
     * accepted in silence.
     *
     * | config                          | expected                                |
     * |---------------------------------|-----------------------------------------|
     * | no keys                         | error: requires 'executable-path'       |
     * | executable-path                 | valid, no warnings                      |
     * | executable-path + other-args    | valid, no warnings                      |
     * | executable-path + script        | warning: unknown key 'script'           |
     * | executable-path + re-stage      | warning: unknown key 're-stage'         |
     * | executable-path + files         | error: CLI-only key                     |
     * | executable-path + near-miss key | warning + did-you-mean suggestion       |
     *
     * @test
     * @dataProvider scriptJobKeyCases
     *
     * @param array<string, mixed> $config
     */
    public function it_validates_the_keys_of_script_jobs(
        array $config,
        ?string $expectedError,
        ?string $expectedWarning,
        bool $expectsRejection = false
    ) {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('runner', ['type' => 'script'] + $config, $result, new JobRegistry());

        if ($expectedError !== null) {
            $this->assertTrue($result->hasErrors(), 'Expected a hard error for this config');
            $this->assertStringContainsString($expectedError, implode(' | ', $result->getErrors()));
            // Two shapes of error, and the difference is the point: the shape
            // guards (missing `executable-path`) REJECT the config and return
            // null, while the key validation records the error and still hands
            // back the job. A rejected shape that yielded an instance anyway
            // would build an empty command that exits 0 — the job would be
            // reported as passing while running nothing.
            if ($expectsRejection) {
                $this->assertNull($job, 'a rejected config must not produce a job');
            } else {
                $this->assertNotNull($job, 'a key-level error still yields the job');
            }
            return;
        }

        $this->assertFalse($result->hasErrors(), 'Unexpected error: ' . implode(' | ', $result->getErrors()));
        $this->assertNotNull($job);

        if ($expectedWarning === null) {
            $this->assertEmpty($result->getWarnings(), 'Unexpected warning: ' . implode(' | ', $result->getWarnings()));
            return;
        }
        $this->assertStringContainsString($expectedWarning, implode(' | ', $result->getWarnings()));
    }

    /** @return array<string, array{array<string, mixed>, ?string, ?string}> */
    public function scriptJobKeyCases(): array
    {
        return [
            'no keys at all' => [
                [], "script jobs require an 'executable-path' key.", null, true,
            ],
            'executable-path only' => [
                ['executable-path' => './run-tests'], null, null,
            ],
            'executable-path + other-arguments' => [
                ['executable-path' => './run-tests', 'other-arguments' => '--shard=1'], null, null,
            ],
            'script key is not understood by this type' => [
                ['executable-path' => './run-tests', 'script' => 'echo hi'],
                null,
                "unknown key 'script' for type 'script'.",
            ],
            're-stage belongs to custom jobs' => [
                ['executable-path' => './run-tests', 're-stage' => true],
                null,
                "unknown key 're-stage' for type 'script'.",
            ],
            'CLI-only key is a hard error' => [
                ['executable-path' => './run-tests', 'files' => ['src']],
                "key 'files' is CLI-only",
                null,
            ],
            'near-miss key gets a suggestion' => [
                ['executable-path' => './run-tests', 'other-argument' => '--x'],
                null,
                "Did you mean 'other-arguments'?",
            ],
        ];
    }

    /** @test A CLI-only key on a custom job is the same misconfiguration as on any other type */
    public function it_errors_when_a_custom_job_declares_a_cli_only_key()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('formateo', [
            'type'   => 'custom',
            'script' => 'vendor/bin/pint',
            'files'  => ['src'],
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $this->assertStringContainsString("key 'files' is CLI-only", implode(' | ', $result->getErrors()));
    }

    /**
     * @test
     * Anchors CON-007 of spec-design-files-flag.md (revised by BUG-9):
     * declaring `files`, `files-from` or `exclude-pattern` as a static job
     * key is a hard error, not a warning. The flags are exclusively CLI
     * and baking volatile input into a job is treated as a misconfiguration.
     */
    public function it_errors_when_job_declares_cli_only_files_keys_in_config()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type'        => 'phpstan',
            'paths'       => ['src'],
            'files'       => ['src/X.php'],
            'files-from'  => 'changed.txt',
            'exclude-pattern' => 'tests/**',
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errors = implode("\n", $result->getErrors());
        $this->assertStringContainsString("Job 'phpstan_src': key 'files' is CLI-only", $errors);
        $this->assertStringContainsString("Job 'phpstan_src': key 'files-from' is CLI-only", $errors);
        $this->assertStringContainsString("Job 'phpstan_src': key 'exclude-pattern' is CLI-only", $errors);
    }

    /** @test */
    public function it_does_not_warn_for_valid_custom_job_keys()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('audit', [
            'type' => 'custom',
            'script' => 'composer audit',
            'ignore-errors-on-exit' => true,
            'fail-fast' => false,
        ], $result, new JobRegistry());

        $this->assertEmpty($result->getWarnings());
        $this->assertFalse($result->hasErrors());
    }

    /**
     * @test
     * @dataProvider everyTypeThatRunsACommand
     *
     * The keys no tool in particular owns. The types do not share one list of
     * known keys, so one missing from a list is a warning for whoever uses it
     * there and nowhere else.
     *
     * @param array<string, string[]> $paths
     */
    public function every_type_takes_the_keys_common_to_all(string $type, array $paths)
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('test', $paths + [
            'type'                  => $type,
            'executable-path'       => 'bin/tool',
            'executable-prefix'     => 'docker exec app',
            'other-arguments'       => '--verbose',
            'execution'             => ExecutionMode::FULL,
            'accelerable'           => false,
            'cores'                 => 1,
            'ignore-errors-on-exit' => true,
            'fail-fast'             => false,
            'warn-after'            => 10,
            'fail-after'            => 20,
            'timeout'               => 30,
            'memory'                => 100,
            'junit'                 => 'junit.xml',
        ], $result, new JobRegistry());

        $this->assertSame([], $result->getErrors());
        $this->assertSame([], $result->getWarnings());
    }

    /** @return array<string, array{string, array<string, string[]>}> */
    public function everyTypeThatRunsACommand(): array
    {
        $withoutPaths = ['phpunit', 'paratest', 'script'];
        $rows = [];
        // commit-msg runs no command, and rejects most of these keys.
        foreach (array_diff((new JobRegistry())->supportedTypes(), ['commit-msg']) as $type) {
            $rows[$type] = [$type, in_array($type, $withoutPaths, true) ? [] : ['paths' => ['src']]];
        }

        return $rows;
    }

    /** @test */
    public function it_warns_when_paths_is_string_outside_argument_map()
    {
        // phpmd has paths handled manually (not in ARGUMENT_MAP), so the common key validation must catch it
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_test', [
            'type' => 'phpmd',
            'paths' => 'src',
            'rules' => 'codesize',
        ], $result, new JobRegistry());

        $found = false;
        foreach ($result->getWarnings() as $w) {
            if (strpos($w, 'paths') !== false && strpos($w, 'array') !== false) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'Expected warning about paths not being an array');
    }

    /** @test */
    public function it_warns_when_rules_is_not_string()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_test', [
            'type' => 'phpmd',
            'paths' => ['src'],
            'rules' => 123,
        ], $result, new JobRegistry());

        $found = false;
        foreach ($result->getWarnings() as $w) {
            if (strpos($w, 'rules') !== false && strpos($w, 'string') !== false) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'Expected warning about rules not being a string');
    }

    /** @test */
    public function it_parses_job_with_fast_execution()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'      => 'phpstan',
            'paths'     => ['src'],
            'execution' => 'fast',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEquals('fast', $job->getExecution());
    }

    /** @test */
    public function it_parses_job_with_fast_branch_execution()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'      => 'phpstan',
            'paths'     => ['src'],
            'execution' => 'fast-branch',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEquals('fast-branch', $job->getExecution());
    }

    /** @test */
    public function it_defaults_execution_to_null()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'  => 'phpstan',
            'paths' => ['src'],
        ], $result, new JobRegistry());

        $this->assertNull($job->getExecution());
    }

    /**
     * @test
     * invalid execution must produce the exact error string AND return null.
     */
    public function it_reports_error_and_returns_null_for_invalid_execution_mode()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'      => 'phpstan',
            'execution' => 'invalid',
        ], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertErrorEquals(
            "Job 'phpstan_src': 'execution' must be one of: full, fast, fast-branch, fast-dirty.",
            $result
        );
    }

    /** @test */
    public function execution_does_not_trigger_unknown_key_warning_in_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type'      => 'phpstan',
            'paths'     => ['src'],
            'execution' => 'full',
        ], $result, new JobRegistry());

        $unknownWarnings = array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, 'execution') !== false && strpos($w, 'nknown') !== false;
        });
        $this->assertEmpty($unknownWarnings);
    }

    /**
     * @test
     * @dataProvider validExecutionModeProvider
     */
    public function it_accepts_all_valid_execution_modes(string $mode)
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_src', [
            'type'      => 'phpstan',
            'paths'     => ['src'],
            'execution' => $mode,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEquals($mode, $job->getExecution());
    }

    public function validExecutionModeProvider(): array
    {
        return [
            'full'        => ['full'],
            'fast'        => ['fast'],
            'fast-branch' => ['fast-branch'],
        ];
    }

    /** @test */
    public function executable_prefix_is_a_known_key_for_tool_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type' => 'phpstan',
            'paths' => ['src'],
            'executable-prefix' => 'docker exec -i app',
        ], $result, new JobRegistry());

        $unknownWarnings = array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, 'executable-prefix') !== false && strpos($w, 'nknown') !== false;
        });
        $this->assertEmpty($unknownWarnings);
    }

    /** @test */
    public function executable_prefix_null_is_a_known_key_for_tool_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type' => 'phpstan',
            'paths' => ['src'],
            'executable-prefix' => null,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $unknownWarnings = array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, 'executable-prefix') !== false;
        });
        $this->assertEmpty($unknownWarnings);
    }

    /** @test */
    public function executable_prefix_is_a_known_key_for_custom_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('lint_js', [
            'type' => 'custom',
            'script' => 'npm run lint',
            'executable-prefix' => 'docker exec -i app',
        ], $result, new JobRegistry());

        $unknownWarnings = array_filter($result->getWarnings(), function (string $w) {
            return strpos($w, 'executable-prefix') !== false;
        });
        $this->assertEmpty($unknownWarnings);
    }

    /**
     * The value of a job's own `executable-prefix` (factors.md). A string is
     * the prefix, and `''` or `null` ask for none. Anything else was taken for
     * "none" too, without a word: the job ran without its own prefix and
     * without the one it would have inherited.
     *
     * @test
     * @dataProvider executablePrefixValues
     * @param array<string, mixed> $job
     * @param mixed $value
     */
    public function the_executable_prefix_of_a_job_is_a_string_or_null(array $job, $value, bool $valid)
    {
        $result = new ValidationResult();

        JobConfiguration::fromArray('tool', $job + ['executable-prefix' => $value], $result, new JobRegistry());

        $this->assertSame(
            $valid ? [] : ["Job 'tool': 'executable-prefix' must be a string or null."],
            $result->getErrors()
        );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: mixed, 2: bool}> */
    public function executablePrefixValues(): array
    {
        // One type for each list of known keys: the check is the same for the three
        $types = [
            'tool'   => ['type' => 'phpstan', 'paths' => ['src']],
            'custom' => ['type' => 'custom', 'script' => 'npm run lint'],
            'script' => ['type' => 'script', 'executable-path' => 'bin/check'],
        ];
        $values = [
            'a prefix'                   => ['docker exec -i app', true],
            'an empty string, for none'  => ['', true],
            'null, for none'             => [null, true],
            'a list'                     => [['docker', 'exec'], false],
            'an integer'                 => [5, false],
            'zero'                       => [0, false],
            'false, which is not null'   => [false, false],
            'true'                       => [true, false],
            'a float'                    => [1.5, false],
        ];

        $cases = [];
        foreach ($types as $type => $job) {
            foreach ($values as $class => [$value, $valid]) {
                $cases["$type · $class"] = [$job, $value, $valid];
            }
        }
        return $cases;
    }

    /** @test commit-msg takes no prefix at all, and says so: that error is the only one. */
    public function a_commit_msg_job_reports_its_executable_prefix_once_whatever_the_value()
    {
        $result = new ValidationResult();

        JobConfiguration::fromArray('msg', ['type' => 'commit-msg', 'executable-prefix' => ['docker']], $result, new JobRegistry());

        $this->assertSame(
            ["Job 'msg': key 'executable-prefix' is not applicable to type 'commit-msg'."],
            $result->getErrors()
        );
    }

    /** @test */
    public function it_validates_v3_only_type_when_job_registry_provided()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('fixer_src', [
            'type'   => 'php-cs-fixer',
            'paths'  => ['src'],
            'config' => '.php-cs-fixer.dist.php',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertEquals('php-cs-fixer', $job->getType());
    }

    /** @test */
    public function it_validates_v3_only_type_rector_when_job_registry_provided()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('rector_src', [
            'type'   => 'rector',
            'paths'  => ['src'],
            'config' => 'rector.php',
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertEquals('rector', $job->getType());
    }

    /** @test */
    public function it_still_rejects_unknown_type_when_both_registries_provided()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('bad_job', [
            'type' => 'nonexistent',
        ], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertTrue($result->hasErrors());
        $this->assertStringContainsString('not a supported tool', $result->getErrors()[0]);
    }

    /** @test */
    public function it_accepts_cores_as_positive_integer()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpcs_src', [
            'type'  => 'phpcs',
            'paths' => ['src'],
            'cores' => 4,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings(), 'cores as valid int should not emit warnings');
        $this->assertNotNull($job);
        $this->assertSame(4, $job->getConfig()['cores']);
    }

    /** @test */
    public function it_warns_when_cores_is_not_a_positive_integer()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'  => 'phpcs',
            'paths' => ['src'],
            'cores' => 0,
        ], $result, new JobRegistry());

        $warningText = implode(' ', $result->getWarnings());
        $this->assertStringContainsString("Job 'phpcs_src'", $warningText);
        $this->assertStringContainsString("'cores'", $warningText);
        $this->assertStringContainsString('must be a positive integer', $warningText);
    }

    /** @test */
    public function it_warns_when_cores_is_a_string()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'  => 'phpcs',
            'paths' => ['src'],
            'cores' => '4',
        ], $result, new JobRegistry());

        $warnings = $result->getWarnings();
        $found = false;
        foreach ($warnings as $w) {
            if (strpos($w, "'cores' must be a positive integer") !== false) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'string value should produce a positive-integer warning');
    }

    /** @test */
    public function it_warns_when_cores_coexists_with_phpcs_parallel()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 8,
            'cores'    => 2,
        ], $result, new JobRegistry());

        $warningText = implode(' ', $result->getWarnings());
        $this->assertStringContainsString("Job 'phpcs_src'", $warningText);
        $this->assertStringContainsString("'cores' overrides 'parallel'", $warningText);
        $this->assertStringContainsString('cores=2', $warningText);
        $this->assertStringContainsString('parallel=8', $warningText);
    }

    /** @test */
    public function it_warns_when_cores_coexists_with_paratest_processes()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('paratest_all', [
            'type'      => 'paratest',
            'processes' => 4,
            'cores'     => 2,
        ], $result, new JobRegistry());

        $warnings = $result->getWarnings();
        $found = false;
        foreach ($warnings as $w) {
            if (strpos($w, "'cores' overrides 'processes'") !== false) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found);
    }

    /** @test */
    public function it_does_not_warn_when_only_cores_or_only_native_thread_key_is_set()
    {
        $onlyCores = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'  => 'phpcs',
            'paths' => ['src'],
            'cores' => 4,
        ], $onlyCores, new JobRegistry());

        $onlyNative = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 4,
        ], $onlyNative, new JobRegistry());

        $this->assertFalse($this->warningsContain($onlyCores->getWarnings(), 'overrides'));
        $this->assertFalse($this->warningsContain($onlyNative->getWarnings(), 'overrides'));
    }

    /** @test */
    public function cores_is_accepted_on_custom_jobs_without_unknown_key_warning()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('paratest_wrapper', [
            'type'   => 'custom',
            'script' => 'vendor/bin/paratest --processes=4',
            'cores'  => 4,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), "unknown key 'cores'"));
    }

    /** @test */
    public function phpstan_with_cores_is_budget_only_and_emits_no_conflict_warning()
    {
        // phpstan has no CLI flag for workers, so it is absent from THREAD_ARG_KEYS.
        // Declaring cores: 4 next to phpstan-native keys must NOT trigger a conflict warning.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'config' => 'qa/phpstan.neon',
            'cores'  => 4,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'overrides'));
    }

    /** @test */
    public function it_warns_when_cores_coexists_with_phpcbf_parallel()
    {
        // phpcbf inherits PhpcsJob's controllable capability — declaring both
        // `cores` and `parallel` must emit the same conflict warning as phpcs.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcbf_src', [
            'type'     => 'phpcbf',
            'paths'    => ['src'],
            'parallel' => 8,
            'cores'    => 2,
        ], $result, new JobRegistry());

        $warningText = implode(' ', $result->getWarnings());
        $this->assertStringContainsString("Job 'phpcbf_src'", $warningText);
        $this->assertStringContainsString("'cores' overrides 'parallel'", $warningText);
        $this->assertStringContainsString('cores=2', $warningText);
        $this->assertStringContainsString('parallel=8', $warningText);
    }

    /** @test */
    public function it_warns_when_cores_is_declared_on_a_single_threaded_tool_phpmd()
    {
        // phpmd has no internal threading; cores>1 reserves slots in the budget
        // without benefit and slows admission of other jobs.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_src', [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
            'cores' => 4,
        ], $result, new JobRegistry());

        $warningText = implode(' ', $result->getWarnings());
        $this->assertStringContainsString("Job 'phpmd_src'", $warningText);
        $this->assertStringContainsString('single-threaded', $warningText);
        $this->assertStringContainsString("'cores'", $warningText);
    }

    /** @test */
    public function it_warns_when_cores_is_declared_on_a_single_threaded_tool_phpunit()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpunit_all', [
            'type'  => 'phpunit',
            'cores' => 4,
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), 'single-threaded'));
    }

    /** @test */
    public function it_warns_when_cores_is_declared_on_a_single_threaded_tool_phpcpd()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcpd_src', [
            'type'  => 'phpcpd',
            'paths' => ['src'],
            'cores' => 4,
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), 'single-threaded'));
    }

    /** @test */
    public function it_does_not_warn_when_cores_is_one_on_single_threaded_tool()
    {
        // cores: 1 is the effective default for non-threaded jobs; declaring
        // it explicitly is harmless documentation and must not warn.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_src', [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
            'cores' => 1,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'single-threaded'));
    }

    /** @test */
    public function it_does_not_warn_about_single_threaded_when_cores_absent()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_src', [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'single-threaded'));
    }

    /** @test */
    public function it_warns_when_native_thread_flag_is_negative_without_cores()
    {
        // Symmetric with `cores: -1`: the native flag is interchangeable
        // with cores, so the same positive-integer guard must apply.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => -1,
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), "'parallel' must be a positive integer"));
    }

    /** @test */
    public function it_warns_when_native_thread_flag_is_a_string_without_cores()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => '4',
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), "'parallel' must be a positive integer"));
    }

    /** @test */
    public function it_warns_when_native_thread_flag_is_zero_on_psalm()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('psalm_src', [
            'type'    => 'psalm',
            'paths'   => ['src'],
            'threads' => 0,
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), "'threads' must be a positive integer"));
    }

    /** @test */
    public function it_warns_when_native_thread_flag_is_negative_on_paratest()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('paratest_all', [
            'type'      => 'paratest',
            'processes' => -3,
        ], $result, new JobRegistry());

        $this->assertTrue($this->warningsContain($result->getWarnings(), "'processes' must be a positive integer"));
    }

    /** @test */
    public function it_does_not_warn_when_native_thread_flag_has_valid_positive_int()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 4,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), "must be a positive integer"));
    }

    /** @test */
    public function it_does_not_validate_native_thread_flag_when_cores_is_also_declared()
    {
        // When both forms are declared, the existing conflict warning fires
        // and `cores` wins at runtime; the per-format positive-integer check
        // on the native flag would be a redundant noise message.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'cores'    => 2,
            'parallel' => -1,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), "'parallel' must be a positive integer"));
        // the conflict warning still fires
        $this->assertTrue($this->warningsContain($result->getWarnings(), "'cores' overrides 'parallel'"));
    }

    /** @test */
    public function it_does_not_warn_about_single_threaded_when_type_is_custom()
    {
        // custom jobs may run scripts with their own internal parallelism
        // (npx eslint --concurrency=N, etc.) that the system cannot inspect.
        // The user knows what they execute; do not emit the single-threaded
        // warning even with cores>1.
        $result = new ValidationResult();
        JobConfiguration::fromArray('eslint_src', [
            'type'   => 'custom',
            'script' => 'npx eslint src/',
            'cores'  => 4,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'single-threaded'));
    }

    /** @param string[] $warnings */
    private function warningsContain(array $warnings, string $needle): bool
    {
        foreach ($warnings as $w) {
            if (strpos($w, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @test */
    public function it_parses_warn_after_and_fail_after()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpunit_job', [
            'type'       => 'phpunit',
            'warn-after' => 60,
            'fail-after' => 180,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertSame(60, $job->getWarnAfter());
        $this->assertSame(180, $job->getFailAfter());
        $this->assertTrue($job->hasThreshold());
    }

    /** @test */
    public function it_parses_warn_after_alone()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpcs_job', [
            'type'       => 'phpcs',
            'warn-after' => 5,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertSame(5, $job->getWarnAfter());
        $this->assertNull($job->getFailAfter());
    }

    /** @test */
    public function it_returns_null_threshold_when_not_declared()
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_job', [
            'type' => 'phpstan',
        ], $result, new JobRegistry());

        $this->assertNull($job->getWarnAfter());
        $this->assertNull($job->getFailAfter());
        $this->assertFalse($job->hasThreshold());
    }

    /** @test */
    public function it_rejects_warn_after_greater_or_equal_to_fail_after_in_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpunit_job', [
            'type'       => 'phpunit',
            'warn-after' => 60,
            'fail-after' => 45,
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getErrors());
        $this->assertStringContainsString("Job 'phpunit_job'", $errorText);
        $this->assertStringContainsString("'warn-after'", $errorText);
        $this->assertStringContainsString("'fail-after'", $errorText);
        $this->assertStringContainsString('must be less than', $errorText);
        $this->assertStringContainsString('(60)', $errorText);
        $this->assertStringContainsString('(45)', $errorText);
    }

    /**
     * @test
     * @dataProvider validTimeouts
     */
    public function it_warns_about_the_thresholds_a_timeout_makes_unreachable(array $config, array $warnings): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('tests', ['type' => 'phpunit'] + $config, $result, new JobRegistry());

        $this->assertSame([], $result->getErrors());
        $this->assertSame($warnings, $result->getWarnings());
    }

    public function validTimeouts(): array
    {
        $unreachable = static function (string $key): string {
            return "Job 'tests': 'timeout' (60) is lower than '$key' (61), which will never be reached.";
        };
        return [
            'alone'                    => [['timeout' => 1], []],
            // null is "no limit": what a job writes to drop the timeout it extends.
            'null'                     => [['timeout' => null], []],
            'null, with thresholds'    => [['timeout' => null, 'warn-after' => 10, 'fail-after' => 61], []],
            'above both thresholds'    => [['timeout' => 60, 'warn-after' => 10, 'fail-after' => 59], []],
            'equal to fail-after'      => [['timeout' => 60, 'fail-after' => 60], []],
            'below fail-after'         => [['timeout' => 60, 'fail-after' => 61], [$unreachable('fail-after')]],
            'below warn-after'         => [['timeout' => 60, 'warn-after' => 61], [$unreachable('warn-after')]],
        ];
    }

    /**
     * @test
     * @dataProvider invalidTimeouts
     * @param mixed $timeout
     */
    public function it_rejects_a_timeout_that_is_not_a_positive_integer(string $type, $timeout, string $error): void
    {
        $result = new ValidationResult();
        $config = ['type' => $type, 'timeout' => $timeout] + ($type === 'custom' ? ['script' => 'true'] : []);
        JobConfiguration::fromArray('tests', $config, $result, new JobRegistry());

        $this->assertSame([$error], $result->getErrors());
        $this->assertSame([], $result->getWarnings());
    }

    public function invalidTimeouts(): array
    {
        $error = "Job 'tests': 'timeout' must be a positive integer (seconds).";
        return [
            'zero'       => ['phpunit', 0, $error],
            'negative'   => ['custom', -1, $error],
            'string'     => ['phpunit', '60', $error],
            'float'      => ['phpunit', 1.5, $error],
            'false'      => ['phpunit', false, $error],
            'commit-msg' => ['commit-msg', 60, "Job 'tests': key 'timeout' is not applicable to type 'commit-msg'."],
        ];
    }

    /** @test */
    public function it_rejects_zero_warn_after_in_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_job', [
            'type'       => 'phpcs',
            'warn-after' => 0,
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = $result->getErrors()[0];
        $this->assertStringContainsString("Job 'phpcs_job'", $errorText);
        $this->assertStringContainsString("'warn-after'", $errorText);
        $this->assertStringContainsString('positive integer', $errorText);
        $this->assertStringContainsString('seconds', $errorText);
    }

    /** @test */
    public function it_rejects_non_integer_threshold_in_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_job', [
            'type'       => 'phpcs',
            'warn-after' => 'fast',
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = $result->getErrors()[0];
        $this->assertStringContainsString("'warn-after'", $errorText);
        $this->assertStringContainsString('positive integer', $errorText);
    }

    /**
     * @test
     * BUG-10: time-budget inside a job is now a hard error (was a warning).
     * conf:check exits 1 and the suggestion to use warn-after/fail-after stays
     * in the message.
     */
    public function it_errors_when_time_budget_is_declared_in_a_job()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpunit_job', [
            'type'        => 'phpunit',
            'time-budget' => ['warn-after' => 60],
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getErrors());
        $this->assertStringContainsString("Job 'phpunit_job'", $errorText);
        $this->assertStringContainsString("'time-budget'", $errorText);
        $this->assertStringContainsString('not valid in jobs', $errorText);
        $this->assertStringContainsString("'warn-after'/'fail-after'", $errorText);
    }

    /** @test */
    public function threshold_keys_are_known_for_typed_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpunit_job', [
            'type'       => 'phpunit',
            'warn-after' => 60,
            'fail-after' => 180,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'unknown key'));
    }

    /** @test */
    public function threshold_keys_are_known_for_custom_jobs()
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('lint_js', [
            'type'       => 'custom',
            'script'     => 'npm run lint',
            'warn-after' => 30,
            'fail-after' => 90,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertFalse($this->warningsContain($result->getWarnings(), 'unknown key'));
    }

    /** @test */
    public function it_accepts_short_form_memory_as_positive_integer(): void
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => 2000,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $threshold = $job->getMemoryThreshold();
        $this->assertNotNull($threshold);
        $this->assertSame(2000, $threshold->getWarnAbove());
        $this->assertTrue($threshold->isShortForm());
        $this->assertSame(2000, $job->getMemoryReserve());
        $this->assertTrue($job->hasMemoryThreshold());
    }

    /** @test */
    public function it_accepts_extended_form_memory_with_warn_and_fail_above(): void
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpunit_job', [
            'type'   => 'phpunit',
            'memory' => ['warn-above' => 1500, 'fail-above' => 2000],
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $threshold = $job->getMemoryThreshold();
        $this->assertNotNull($threshold);
        $this->assertSame(1500, $threshold->getWarnAbove());
        $this->assertSame(2000, $threshold->getFailAbove());
        $this->assertFalse($threshold->isShortForm());
        $this->assertNull($job->getMemoryReserve());
    }

    /** @test */
    public function it_returns_null_memory_threshold_when_not_declared(): void
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_job', [
            'type' => 'phpstan',
        ], $result, new JobRegistry());

        $this->assertNull($job->getMemoryThreshold());
        $this->assertNull($job->getMemoryReserve());
        $this->assertFalse($job->hasMemoryThreshold());
    }

    /** @test */
    public function it_rejects_zero_memory_short_form(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => 0,
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = $result->getErrors()[0];
        $this->assertStringContainsString("Job 'phpstan_job'", $errorText);
        $this->assertStringContainsString("'memory'", $errorText);
        $this->assertStringContainsString('positive integer', $errorText);
        $this->assertStringContainsString('MB', $errorText);
    }

    /** @test */
    public function it_rejects_negative_memory_short_form(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => -100,
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = $result->getErrors()[0];
        $this->assertStringContainsString("'memory'", $errorText);
        $this->assertStringContainsString('positive integer', $errorText);
    }

    /** @test */
    public function it_rejects_warn_above_greater_or_equal_to_fail_above_in_memory(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpunit_job', [
            'type'   => 'phpunit',
            'memory' => ['warn-above' => 2000, 'fail-above' => 1500],
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getErrors());
        $this->assertStringContainsString("Job 'phpunit_job'", $errorText);
        $this->assertStringContainsString("'warn-above'", $errorText);
        $this->assertStringContainsString("'fail-above'", $errorText);
        $this->assertStringContainsString('must be less than', $errorText);
        $this->assertStringContainsString('(2000)', $errorText);
        $this->assertStringContainsString('(1500)', $errorText);
        $this->assertStringContainsString("in 'memory'", $errorText);
    }

    /** @test */
    public function it_rejects_string_memory_value(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => '2000',
        ], $result, new JobRegistry());

        $this->assertTrue($result->hasErrors());
        $errorText = $result->getErrors()[0];
        $this->assertStringContainsString("Job 'phpstan_job'", $errorText);
        $this->assertStringContainsString("'memory'", $errorText);
        $this->assertStringContainsString('must be either a positive integer (MB) or an object', $errorText);
        $this->assertStringContainsString("'warn-above'/'fail-above'", $errorText);
    }

    /** @test */
    public function memory_key_is_known_for_typed_jobs(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => 2000,
        ], $result, new JobRegistry());

        $this->assertFalse($this->warningsContain($result->getWarnings(), 'unknown key'));
    }

    /** @test */
    public function memory_key_is_known_for_custom_jobs(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('lint_js', [
            'type'   => 'custom',
            'script' => 'npm run lint',
            'memory' => 512,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertFalse($this->warningsContain($result->getWarnings(), 'unknown key'));
    }


    /**
     * @test
     * @dataProvider removedCamelCaseKeysProvider
     *
     * The camelCase keys deprecated in 3.3 are rejected in 4.0 on every job
     * type: on a mapped type they would otherwise degrade to an unknown-key
     * warning (and the job would run with the default executable); on
     * `custom` they would surface as the unrelated "requires script or
     * executable-path" error.
     */
    public function it_rejects_the_camel_case_keys_removed_in_4_0(string $type, string $oldKey, string $newKey): void
    {
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('the_job', [
            'type'  => $type,
            $oldKey => 'x',
        ], $result, new JobRegistry());

        $this->assertNull($job);
        $this->assertContains("Job 'the_job': key '$oldKey' was removed in 4.0. Use '$newKey'.", $result->getErrors());
        $this->assertEmpty($result->getDeprecations(), 'a removed key is an error, not a deprecation');
    }

    public function removedCamelCaseKeysProvider(): array
    {
        $keys = [
            'executablePath'     => 'executable-path',
            'otherArguments'     => 'other-arguments',
            'ignoreErrorsOnExit' => 'ignore-errors-on-exit',
            'failFast'           => 'fail-fast',
        ];

        $cases = [];
        foreach (['phpstan', 'custom'] as $type) {
            foreach ($keys as $oldKey => $newKey) {
                $cases["$type / $oldKey"] = [$type, $oldKey, $newKey];
            }
        }

        return $cases;
    }

    /** @test */
    public function it_reports_every_removed_key_present_not_only_the_first(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('the_job', [
            'type'           => 'phpstan',
            'executablePath' => 'vendor/bin/phpstan',
            'failFast'       => true,
        ], $result, new JobRegistry());

        $this->assertSame([
            "Job 'the_job': key 'executablePath' was removed in 4.0. Use 'executable-path'.",
            "Job 'the_job': key 'failFast' was removed in 4.0. Use 'fail-fast'.",
        ], $result->getErrors());
    }

    /** @test */
    public function it_accepts_short_form_memory_value_of_exactly_one(): void
    {
        // Kills LessThan boundary on `$value < 1` short-form memory validator.
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'memory' => 1,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $threshold = $job->getMemoryThreshold();
        $this->assertNotNull($threshold);
        $this->assertSame(1, $threshold->getWarnAbove());
    }

    /** @test */
    public function it_accepts_warn_after_value_of_exactly_one(): void
    {
        // Kills LessThan boundary on `$value < 1` in extractPositiveInt for
        // warn-after / fail-after.
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpcs_job', [
            'type'       => 'phpcs',
            'warn-after' => 1,
            'fail-after' => 2,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertNotNull($job);
        $this->assertSame(1, $job->getWarnAfter());
        $this->assertSame(2, $job->getFailAfter());
    }

    /** @test */
    public function it_accepts_cores_value_of_exactly_one(): void
    {
        // Kills LessThan boundary on `$cores < 1` in validateCoresKey.
        $result = new ValidationResult();
        $job = JobConfiguration::fromArray('phpcs_job', [
            'type'  => 'phpcs',
            'paths' => ['src'],
            'cores' => 1,
        ], $result, new JobRegistry());

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getWarnings(), 'cores=1 must not warn');
        $this->assertNotNull($job);
        $this->assertSame(1, $job->getConfig()['cores']);
    }

    /** @test */
    public function it_does_not_emit_cores_override_warning_when_cores_invalid(): void
    {
        // Kills the ReturnRemoval mutant in validateCoresKey: without the
        // early return after the "must be a positive integer" warning, the
        // function would fall through to the THREAD_ARG_KEYS check and
        // emit a SECOND, spurious "cores overrides parallel" warning even
        // though the cores value is invalid.
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_job', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 8,
            'cores'    => 0,
        ], $result, new JobRegistry());

        $warningText = implode(' ', $result->getWarnings());
        $this->assertStringContainsString('positive integer', $warningText);
        $this->assertStringNotContainsString('overrides', $warningText);
    }

    /** @test */
    public function get_warn_after_returns_null_when_stored_value_is_zero(): void
    {
        // Kills `$value > 0` GreaterThan + LogicalAnd mutants in getWarnAfter().
        // Bypasses fromArray so the invalid value lands in the config.
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['warn-after' => 0]);

        $this->assertNull($job->getWarnAfter());
    }

    /** @test */
    public function get_warn_after_returns_value_one_when_stored_at_boundary(): void
    {
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['warn-after' => 1]);

        $this->assertSame(1, $job->getWarnAfter());
    }

    /** @test */
    public function get_warn_after_returns_null_for_negative_stored_value(): void
    {
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['warn-after' => -5]);

        $this->assertNull($job->getWarnAfter());
    }

    /** @test */
    public function get_fail_after_returns_null_when_stored_value_is_zero(): void
    {
        // Kills `$value > 0` GreaterThan + LogicalAnd mutants in getFailAfter().
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['fail-after' => 0]);

        $this->assertNull($job->getFailAfter());
    }

    /** @test */
    public function get_fail_after_returns_value_one_when_stored_at_boundary(): void
    {
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['fail-after' => 1]);

        $this->assertSame(1, $job->getFailAfter());
    }

    /** @test */
    public function has_threshold_returns_true_when_only_warn_after_is_set(): void
    {
        // Kills LogicalOr `||` -> `&&` mutant in hasThreshold(): with `&&`
        // a single-threshold config would return false.
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['warn-after' => 60]);

        $this->assertTrue($job->hasThreshold());
    }

    /** @test */
    public function has_threshold_returns_true_when_only_fail_after_is_set(): void
    {
        $job = new JobConfiguration('phpcs_job', 'phpcs', ['fail-after' => 180]);

        $this->assertTrue($job->hasThreshold());
    }

    /** @test */
    public function has_threshold_returns_false_when_neither_is_set(): void
    {
        $job = new JobConfiguration('phpcs_job', 'phpcs', []);

        $this->assertFalse($job->hasThreshold());
    }

    /** @test */
    public function get_memory_threshold_returns_null_for_zero_short_form_in_config(): void
    {
        // Kills `$value > 0` GreaterThan in getMemoryThreshold() short-form
        // resolution. Bypasses fromArray so the invalid value lands raw.
        $job = new JobConfiguration('phpstan_job', 'phpstan', ['memory' => 0]);

        $this->assertNull($job->getMemoryThreshold());
    }

    /** @test */
    public function get_memory_threshold_returns_short_form_for_value_one_in_config(): void
    {
        $job = new JobConfiguration('phpstan_job', 'phpstan', ['memory' => 1]);

        $threshold = $job->getMemoryThreshold();
        $this->assertNotNull($threshold);
        $this->assertSame(1, $threshold->getWarnAbove());
        $this->assertTrue($threshold->isShortForm());
    }

    /**
     * @test
     *
     * A malformed memory value (string) triggers the addError with a
     * two-fragment concatenation that must come out verbatim.
     */
    public function memory_key_invalid_type_message_is_assembled_with_exact_text(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_job', [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'memory' => '2000m', // string instead of int/array
        ], $result, new JobRegistry());

        $expected = "Job 'phpstan_job': 'memory' must be either a positive integer (MB) or an object "
            . "with 'warn-above'/'fail-above'.";

        $this->assertContains($expected, $result->getErrors());
    }

    /**
     * @test
     *
     * Three-fragment concatenation — any shuffle or drop produces a
     * different string. Pin the literal verbatim.
     */
    public function single_threaded_cores_warning_message_is_assembled_with_exact_text(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_src', [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
            'cores' => 4,
        ], $result, new JobRegistry());

        $expected = "Job 'phpmd_src': 'phpmd' is single-threaded; 'cores' (4) "
            . "reserves slots in the budget without benefit. Remove the key "
            . "or set 'cores: 1'.";

        $this->assertContains($expected, $result->getWarnings());
    }

    /**
     * @test
     *
     * Without the return, validation falls through to the
     * THREAD_ARG_KEYS branch and may emit a second warning for the
     * native flag override. phpunit has no native thread key in
     * THREAD_ARG_KEYS, but phpcpd / phpmd don't either — choose a
     * single-threaded type that DOES have a possibility of a second
     * warning if the early return is removed: none in the current map.
     *
     * Strategy: count warnings — exactly ONE warning must be emitted
     * for the single-threaded path. With the return removed, control
     * flows through the rest of the function, and since none of the
     * SINGLE_THREADED_TYPES (phpmd, phpunit, phpcpd) are in
     * THREAD_ARG_KEYS, no additional warning is emitted; HOWEVER, the
     * `return` is still meaningful for the contract of the code path,
     * so we test the count == 1 case as a regression guard.
     */
    public function single_threaded_cores_warning_emits_exactly_one_warning(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpmd_src', [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
            'cores' => 4,
        ], $result, new JobRegistry());

        $singleThreaded = array_filter(
            $result->getWarnings(),
            static function (string $w): bool {
                return strpos($w, 'single-threaded') !== false;
            }
        );
        $this->assertCount(1, $singleThreaded, 'exactly one single-threaded warning');
    }

    /**
     * @test
     *
     * Pin the two-fragment concatenation verbatim — phpcs supports `parallel`.
     */
    public function cores_overrides_native_key_warning_message_is_exact(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'cores'    => 4,
            'parallel' => 2,
        ], $result, new JobRegistry());

        $expected = "Job 'phpcs_src': 'cores' overrides 'parallel' (cores=4, parallel=2).";

        $this->assertContains($expected, $result->getWarnings());
    }

    /**
     * @test
     *
     * Drives the boundary: `parallel: 1` must NOT warn (value is valid),
     * while `parallel: 0` MUST warn. The mutant `<= 1` would warn on
     * both, breaking the boundary contract.
     */
    public function native_thread_flag_boundary_accepts_one_rejects_zero(): void
    {
        // value=1 — valid, no warning
        $resultOk = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 1,
        ], $resultOk, new JobRegistry());

        $parallelWarnings = array_filter(
            $resultOk->getWarnings(),
            static function (string $w): bool {
                return strpos($w, "'parallel' must be a positive integer") !== false;
            }
        );
        $this->assertCount(0, $parallelWarnings, 'parallel=1 is valid; no warning expected');

        // value=0 — invalid, must warn
        $resultKo = new ValidationResult();
        JobConfiguration::fromArray('phpcs_src', [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'parallel' => 0,
        ], $resultKo, new JobRegistry());

        $parallelWarningsKo = array_filter(
            $resultKo->getWarnings(),
            static function (string $w): bool {
                return strpos($w, "'parallel' must be a positive integer") !== false;
            }
        );
        $this->assertCount(1, $parallelWarningsKo, 'parallel=0 must warn');
    }

    /**
     * @test
     *
     * Two-fragment concatenation — pin the literal verbatim.
     */
    public function cli_only_key_error_message_is_assembled_with_exact_text(): void
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('phpstan_src', [
            'type'  => 'phpstan',
            'paths' => ['src'],
            'files' => ['src/X.php'],
        ], $result, new JobRegistry());

        $expected = "Job 'phpstan_src': key 'files' is CLI-only and cannot be declared in jobs. "
            . "Use --files on the command line instead.";

        $this->assertContains($expected, $result->getErrors());
    }

    /**
     * FEAT-25: `junit` is a known key for every type and its value is checked.
     *
     * @test
     * @dataProvider junitKeyCases
     * @param array<string, mixed> $config
     * @param string[] $expectedWarnings
     */
    public function it_validates_the_junit_key(string $type, array $config, array $expectedWarnings): void
    {
        $result = new ValidationResult();

        JobConfiguration::fromArray('j', array_merge(['type' => $type], $config), $result, new JobRegistry());

        $this->assertSame($expectedWarnings, $result->getWarnings());
        $this->assertSame([], $result->getErrors());
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string[]}>
     */
    public function junitKeyCases(): array
    {
        $notAPath = "Job 'j': key 'junit' expects a non-empty string (the path of a junit XML file).";

        return [
            'custom with junit (map-less type)' => ['custom', ['script' => 'true', 'junit' => 'out.xml'], []],
            'pest with junit (typed)'           => ['pest', ['junit' => 'out.xml'], []],
            'phpunit, junit equal to log-junit' => ['phpunit', ['junit' => 'j.xml', 'log-junit' => 'j.xml'], []],
            'phpunit, junit differs from log-junit' => ['phpunit', ['junit' => 'mine.xml', 'log-junit' => 'tool.xml'], [
                "Job 'j': 'junit' (mine.xml) differs from 'log-junit' (tool.xml); flow --repeat reads 'mine.xml', but the tool writes 'tool.xml'.",
            ]
            ],
            'empty junit on custom'             => ['custom', ['script' => 'true', 'junit' => ''], [$notAPath]],
            'array junit on phpunit'            => ['phpunit', ['junit' => ['out.xml']], [$notAPath]],
            'empty junit next to a log-junit'   => ['phpunit', ['junit' => '', 'log-junit' => 'tool.xml'], [$notAPath]],
        ];
    }
}
