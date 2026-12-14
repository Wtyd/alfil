<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationChecker;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * Unit tests for the pure-validation rules extracted from
 * CheckConfigurationFileCommand in Phase 3b. The 25 existing system tests
 * still cover the rendering surface; these run in milliseconds and target
 * each rule in isolation.
 *
 * `truncateCommand` lives in {@see TruncateCommandTest} (kept in its own
 * file for historical reasons — same target class).
 */
class ConfigurationCheckerTest extends UnitTestCase
{
    private ConfigurationChecker $checker;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->checker = new ConfigurationChecker();
        $this->tmpDir = sys_get_temp_dir() . '/configuration-checker-' . uniqid();
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            // Best-effort cleanup of files created by individual tests.
            foreach (glob($this->tmpDir . '/*') ?: [] as $entry) {
                if (is_dir($entry)) {
                    @rmdir($entry);
                } else {
                    @unlink($entry);
                }
            }
            @rmdir($this->tmpDir);
        }
    }

    // ───────── validateExecutable ─────────

    /** @test */
    public function validate_executable_returns_null_for_empty_string(): void
    {
        $this->assertNull($this->checker->validateExecutable(''));
    }

    /** @test */
    public function validate_executable_returns_null_when_file_exists(): void
    {
        $path = $this->tmpDir . '/my-tool';
        file_put_contents($path, '#!/bin/sh');

        $this->assertNull($this->checker->validateExecutable($path));
    }

    /** @test */
    public function validate_executable_returns_warning_when_missing(): void
    {
        $warning = $this->checker->validateExecutable('/nonexistent/binary');

        $this->assertSame("executable '/nonexistent/binary' not found", $warning);
    }

    /**
     * A multi-word executable (`php artisan`, the Pest artisan runner) is a
     * command line, not a filename: `which 'php artisan'` can never resolve it,
     * so the whole string was reported missing on every machine. Only the first
     * token is a binary; the rest are the tool's own arguments.
     *
     * @test
     * @dataProvider multiWordExecutables
     */
    public function validate_executable_only_resolves_the_first_token(string $executable, bool $expectsWarning): void
    {
        $warning = $this->checker->validateExecutable($executable);

        if ($expectsWarning) {
            $this->assertSame("executable '$executable' not found", $warning);
            return;
        }
        $this->assertNull($warning, "'$executable' should resolve through its first token");
    }

    /** @return array<string, array{string, bool}> */
    public function multiWordExecutables(): array
    {
        $missing = 'definitely-not-a-real-binary-4f2a';

        return [
            'single token on PATH'          => ['sh', false],
            'single token missing'          => [$missing, true],
            'interpreter + script'          => ['sh -c', false],
            'interpreter + script + subcmd' => ['php artisan test', false],
            'surrounding whitespace'        => ['  sh   -c  ', false],
            'missing interpreter'           => ["$missing artisan", true],
        ];
    }

    // ───────── validatePaths ─────────

    /** @test */
    public function validate_paths_returns_empty_for_existing_paths(): void
    {
        $dir = $this->tmpDir . '/src';
        mkdir($dir);

        $this->assertSame([], $this->checker->validatePaths([$dir]));
    }

    /** @test */
    public function validate_paths_returns_one_warning_per_missing_path(): void
    {
        $warnings = $this->checker->validatePaths(['/nope/one', '/nope/two']);

        $this->assertCount(2, $warnings);
        $this->assertSame("path '/nope/one' not found", $warnings[0]);
        $this->assertSame("path '/nope/two' not found", $warnings[1]);
    }

    /** @test */
    public function validate_paths_returns_empty_for_empty_input(): void
    {
        $this->assertSame([], $this->checker->validatePaths([]));
    }

    /**
     * A path may legitimately be a single FILE, not a directory — the guard is
     * "neither a dir nor an existing file". With only directories and missing
     * paths in the fixtures, the two halves of that condition are never told
     * apart, and an `&&` turned into `||` would warn about every file a job
     * points at.
     *
     * @test
     */
    public function validate_paths_accepts_a_path_that_is_a_file_rather_than_a_directory(): void
    {
        $file = $this->tmpDir . '/phpunit.xml';
        file_put_contents($file, '<phpunit/>');

        $this->assertSame([], $this->checker->validatePaths([$file]));
    }

    // ───────── validateJob ─────────

    /**
     * @test
     * validateJob gathers the three rules in order: executable, then paths,
     * then the config files. Each fixture value fails its rule, so a rule that
     * stops feeding the list shows up as a missing warning.
     */
    public function validate_job_reports_every_rule_that_fails_in_order(): void
    {
        $result = new ValidationResult();
        $registry = new JobRegistry();
        $jobConfig = JobConfiguration::fromArray('stan', [
            'type'            => 'phpstan',
            'executable-path' => '/nope/phpstan',
            'paths'           => ['/nope-src'],
            'config'          => '/nope.neon',
        ], $result, $registry);
        $this->assertNotNull($jobConfig);

        $warnings = $this->checker->validateJob($registry->create($jobConfig), $jobConfig);

        $this->assertSame([
            "executable '/nope/phpstan' not found",
            "path '/nope-src' not found",
            "config file '/nope.neon' not found",
        ], $warnings);
    }

    // ───────── validateConfigFiles ─────────

    /** @test */
    public function validate_config_files_checks_config_key(): void
    {
        $warnings = $this->checker->validateConfigFiles(['config' => '/nope.neon']);

        $this->assertSame(["config file '/nope.neon' not found"], $warnings);
    }

    /** @test */
    public function validate_config_files_skips_when_config_key_missing(): void
    {
        $this->assertSame([], $this->checker->validateConfigFiles([]));
    }

    /** @test */
    public function validate_config_files_treats_rules_as_path_when_containing_slash(): void
    {
        $warnings = $this->checker->validateConfigFiles(['rules' => 'qa/missing.xml']);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("rules file 'qa/missing.xml' not found", $warnings[0]);
    }

    /** @test */
    public function validate_config_files_treats_rules_as_path_when_containing_xml(): void
    {
        $warnings = $this->checker->validateConfigFiles(['rules' => 'phpmd-rules.xml']);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("rules file 'phpmd-rules.xml' not found", $warnings[0]);
    }

    /** @test */
    public function validate_config_files_ignores_symbolic_rules_csv(): void
    {
        // No slash, no .xml → treated as symbolic rule list (phpmd categories).
        $warnings = $this->checker->validateConfigFiles(['rules' => 'cleancode,codesize']);

        $this->assertSame([], $warnings);
    }

    // ───────── validateReportsPaths ─────────

    /** @test */
    public function validate_reports_paths_returns_empty_for_writable_dir(): void
    {
        $result = $this->checker->validateReportsPaths(
            ['json' => $this->tmpDir . '/qa.json'],
            'flows.options'
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['warnings']);
    }

    /** @test */
    public function validate_reports_paths_warns_for_missing_parent_dir(): void
    {
        $missing = $this->tmpDir . '/missing/qa.json';

        $result = $this->checker->validateReportsPaths(['json' => $missing], 'flows.options');

        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('does not exist; it will be created on run', $result['warnings'][0]);
    }

    /** @test */
    public function validate_reports_paths_errors_when_existing_file_not_writable(): void
    {
        $path = $this->tmpDir . '/locked.json';
        file_put_contents($path, '{}');
        chmod($path, 0444); // read-only

        try {
            $result = $this->checker->validateReportsPaths(['json' => $path], 'flows.options');

            $this->assertCount(1, $result['errors']);
            $this->assertStringContainsString("'$path' is not writable", $result['errors'][0]);
        } finally {
            chmod($path, 0644);
        }
    }

    /**
     * A non-writable report file is skipped, not a stop sign: the next entry
     * of the `reports` map still gets validated. With `break` the first
     * locked file hides every problem declared behind it.
     *
     * @test
     */
    public function validate_reports_paths_keeps_checking_the_entries_after_a_locked_file(): void
    {
        $locked = $this->tmpDir . '/locked.json';
        file_put_contents($locked, '{}');
        chmod($locked, 0444);

        if (is_writable($locked)) {
            $this->markTestSkipped('running as a user that bypasses file permissions');
        }

        try {
            $result = $this->checker->validateReportsPaths(
                ['json' => $locked, 'sarif' => $this->tmpDir . '/nope/qa.sarif'],
                'flows.options'
            );

            $this->assertCount(1, $result['errors']);
            $this->assertStringContainsString("'$locked' is not writable", $result['errors'][0]);
            $this->assertCount(1, $result['warnings'], 'the sarif entry must still be reached');
            $this->assertStringContainsString('flows.options.reports.sarif', $result['warnings'][0]);
        } finally {
            chmod($locked, 0644);
        }
    }

    /**
     * Both filesystem checks of `validateConfigFiles` accumulate: a job may
     * declare a missing `config` AND a missing `rules` file, and the caller
     * must see both. A fixture with a single missing file cannot tell a full
     * list from one truncated to its first entry.
     *
     * @test
     */
    public function validate_config_files_reports_every_missing_file_not_just_the_first(): void
    {
        $warnings = $this->checker->validateConfigFiles([
            'config' => '/nope.neon',
            'rules'  => 'qa/missing.xml',
        ]);

        $this->assertSame(
            [
                "config file '/nope.neon' not found",
                "rules file 'qa/missing.xml' not found",
            ],
            $warnings
        );
    }

    /** @test */
    public function validate_reports_paths_emits_context_in_messages(): void
    {
        $result = $this->checker->validateReportsPaths(
            ['sarif' => '/proc/missing/qa.sarif'],
            'flows.qa.options'
        );

        $this->assertNotEmpty($result['warnings']);
        $this->assertStringContainsString('flows.qa.options.reports.sarif', $result['warnings'][0]);
    }

    // ───────── executableExists ─────────

    /** @test */
    public function executable_exists_resolves_via_filesystem(): void
    {
        $path = $this->tmpDir . '/my-tool';
        file_put_contents($path, '#!/bin/sh');

        $this->assertTrue($this->checker->executableExists($path));
    }

    /** @test */
    public function executable_exists_resolves_via_path_lookup(): void
    {
        // `sh` exists on $PATH on every CI runner the project supports.
        $this->assertTrue($this->checker->executableExists('sh'));
    }

    /** @test */
    public function executable_exists_returns_false_for_missing(): void
    {
        $this->assertFalse($this->checker->executableExists('definitely-not-a-real-binary-' . uniqid()));
    }

    /**
     * @test
     * @dataProvider commandLineExecutables
     *
     * A declared executable can be a command line. Only its first token is the
     * binary, and it resolves like a bare executable does: as a file, then on
     * the PATH. `{tool}` stands for a file that exists and is neither
     * executable nor on the PATH, so only the filesystem check can find it.
     */
    public function executable_exists_resolves_the_first_token_of_a_command_line(
        string $executable,
        bool $expected
    ): void {
        $tool = $this->tmpDir . '/my-tool';
        file_put_contents($tool, '#!/bin/sh');
        chmod($tool, 0644);

        $this->assertSame(
            $expected,
            $this->checker->executableExists(str_replace('{tool}', $tool, $executable))
        );
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public function commandLineExecutables(): array
    {
        return [
            'a file followed by arguments'           => ['{tool} --flag', true],
            'a PATH binary followed by arguments'    => ['sh -c true', true],
            'a missing binary followed by arguments' => ['definitely-not-a-real-binary run lint', false],
            'a missing binary followed by a file'    => ['definitely-not-a-real-binary {tool}', false],
            'nothing but blanks'                     => ['   ', false],
        ];
    }
}
