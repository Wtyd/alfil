<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 3.7 — `conf:check --format=json` must serialise the FULL execution-option set in
 * its `options` block, with the two budgets shaped symmetrically: both `null` when
 * unset, both objects (`timeBudget{warnAfter,failAfter}` / `memoryBudget{warnAbove,
 * failAbove}`) when declared. The payload the bundled binary emits is what CI and
 * tooling actually parse, so this asserts the complete-and-symmetric schema is
 * embedded in the compiled `.phar`, not merely present in the source.
 *
 * Required as @group release because `timeBudget` was missing from the payload
 * while `memoryBudget` was present; an asserted regression here means the fix is
 * compiled into the distributed binary.
 *
 * @group release
 */
class ConfCheckJsonReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
    }

    /** @test */
    public function options_block_exposes_the_full_set_with_symmetric_budgets(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions([
                'time-budget'   => ['warn-after' => 10, 'fail-after' => 20],
                'memory-budget' => ['warn-above' => 256, 'fail-above' => 512],
            ])
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('options', $decoded);

        $expectedKeys = [
            'processes', 'failFast', 'mainBranch', 'fastBranchFallback', 'executablePrefix',
            'reports', 'timeBudget', 'memoryBudget', 'allocator', 'stats', 'historySize', 'mergeFiles',
        ];
        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $decoded['options'], "options must expose '$key' in the .phar");
        }

        // The regression the fix closes: `timeBudget` was absent while `memoryBudget`
        // was serialised. Both budgets must now round-trip symmetrically as objects.
        $this->assertSame(['warnAfter' => 10, 'failAfter' => 20], $decoded['options']['timeBudget']);
        $this->assertSame(256, $decoded['options']['memoryBudget']['warnAbove']);
        $this->assertSame(512, $decoded['options']['memoryBudget']['failAbove']);
    }

    /**
     * `reports` must keep a map shape whatever its content: encoded from an
     * empty PHP array it came out as `[]`, breaking typed consumers on exactly
     * the configs that declare no reports.
     *
     * @test
     */
    public function empty_reports_serialises_as_an_object(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"reports": {}', $this->getActualOutput());
    }

    /**
     * A job the parser rejects must still be listed, otherwise the documented
     * `jq '.jobs[] | select(.status != "ok")'` recipe reports nothing wrong
     * about the file's worst entry.
     *
     * @test
     */
    public function rejected_jobs_are_listed_with_error_status(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['noop', 'bad_type']]])
            ->setV3Jobs([
                'noop'     => ['type' => 'custom', 'script' => 'true'],
                'bad_type' => ['type' => 'inventado', 'paths' => ['src']],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);

        $statuses = [];
        foreach ($decoded['jobs'] as $job) {
            $statuses[$job['name']] = $job['status'];
        }
        $this->assertArrayHasKey('bad_type', $statuses, 'The rejected job must be present in jobs[]');
        $this->assertSame('error', $statuses['bad_type']);
    }

    /**
     * An `allocator` that is a list could not be shown in its own error: PHP
     * complained about the conversion, and that complaint was all the payload
     * carried, without the rest of the validation.
     *
     * @test
     */
    public function an_allocator_that_is_a_list_is_one_more_error(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3GlobalOptions(['allocator' => ['fifo']])
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertSame(["'allocator' must be one of: fifo, greedy (got array)."], $decoded['errors']);
        $this->assertSame(['noop'], array_column($decoded['jobs'] ?? [], 'name'));
    }

    /**
     * `runner: artisan` builds `php artisan test`. Validating that whole string
     * as a binary name can never resolve, so every Laravel project using the
     * documented runner got a permanent "executable not found" warning.
     *
     * @test
     */
    public function artisan_runner_does_not_report_a_missing_executable(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['pest_artisan']]])
            ->setV3Jobs(['pest_artisan' => ['type' => 'pest', 'runner' => 'artisan']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $issues = implode(' ', $decoded['jobs'][0]['issues']);

        $this->assertSame('php artisan test', $decoded['jobs'][0]['command']);
        $this->assertStringNotContainsString('not found', $issues);
    }

    /**
     * 3.8 — a typo in `runner` used to select the binary runner in silence:
     * `runner` only recognised `artisan`, so anything else fell through to
     * `vendor/bin/pest` without a word from `conf:check` or from the run.
     *
     * The warning is what tells the user their configuration is not doing what
     * they wrote, so it has to travel in the compiled binary: a fix that lives
     * only in the sources leaves every distributed copy silent.
     *
     * @test
     */
    public function an_unknown_runner_is_reported_with_its_fallback_and_a_suggestion(): void
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['pest_typo']]])
            ->setV3Jobs(['pest_typo' => ['type' => 'pest', 'runner' => 'artizan']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);

        $this->assertContains(
            "Job 'pest_typo': unknown value 'artizan' for 'runner' (valid: binary, artisan); "
            . "falling back to 'binary'. Did you mean 'artisan'?",
            $decoded['warnings']
        );
        // The fallback itself is unchanged: the job still runs the binary.
        $this->assertStringNotContainsString('artisan', $decoded['jobs'][0]['command']);
    }

    /**
     * 3.8 — an empty `paths` is not "analyse everything": the tool gets no path
     * at all and most of them answer with a usage error. One job of each type
     * that warns, and one that does have paths.
     *
     * @test
     */
    public function an_empty_paths_list_is_reported_whatever_the_tool(): void
    {
        $types = ['phpcs', 'phpcbf', 'parallel-lint', 'phpstan', 'psalm', 'phpcpd', 'php-cs-fixer', 'pint', 'rector'];
        $jobs = ['with_paths' => ['type' => 'phpcs', 'paths' => ['src']]];
        $expected = [];
        foreach ($types as $type) {
            $jobs[$type] = ['type' => $type, 'paths' => []];
            $expected[] = "Job '$type': key 'paths' is an empty list; the tool will run without any path.";
        }
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => array_keys($jobs)]])
            ->setV3Jobs($jobs);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);

        $this->assertSame(0, $exitCode);
        $this->assertSame($expected, array_values(preg_grep("/key 'paths'/", $decoded['warnings'])));
    }

    /**
     * 4.1 — the payload is written as data. A job's command is free text:
     * `grep '\<TODO\>'` lost its backslashes on the way to stdout — an illegal
     * escape inside a JSON string — and `<info>` its tags.
     *
     * @test
     */
    public function payload_survives_a_command_that_reads_like_console_markup(): void
    {
        $script = "grep -rE '\\<TODO\\>' <info>src</info>";
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['todo']]])
            ->setV3Jobs(['todo' => ['type' => 'custom', 'script' => $script]]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec("$this->alfil conf:check --format=json -q --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertIsArray($decoded, "stdout must be one JSON document, got:\n" . implode("\n", $stdout));
        $this->assertSame($script, $decoded['jobs'][0]['command']);
    }

    /**
     * 4.1 — an unknown key of any length is a warning. Suggesting a known key
     * measures the distance to it, and before PHP 8.0 that function refuses a
     * string over 255 bytes: the PHP 7.4 binary failed the whole configuration
     * with `levenshtein(): Argument string(s) too long`.
     *
     * @test
     */
    public function an_unknown_key_longer_than_255_bytes_is_still_a_warning(): void
    {
        $key = str_repeat('k', 300);
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['noop']]])
            ->setV3Jobs(['noop' => ['type' => 'custom', 'script' => 'true', $key => 1]]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertSame(0, $exitCode, implode("\n", $stdout));
        $this->assertIsArray($decoded);
        $this->assertSame([[], ["Job 'noop': unknown key '$key' for type 'custom'."]], [$decoded['errors'], $decoded['warnings']]);
    }

    public function installedPhpcpdProvider(): array
    {
        return [
            'sebastian/phpcpd: deprecated'                         => ['sebastian/phpcpd', [], true],
            'phpcpd-next/phpcpd: nothing'                          => ['phpcpd-next/phpcpd', [], false],
            'sebastian/phpcpd, the job runs another binary: nothing' => [
                'sebastian/phpcpd', ['executable-path' => 'tools/phpcpd.phar'], false,
            ],
        ];
    }

    /**
     * FEAT-47 · sebastian/phpcpd is abandoned: conf:check says so when the
     * project has it installed and a phpcpd job, read from Composer's
     * installed.json in the directory the command runs in. A job pointed at
     * another binary does not run the package.
     *
     * @test
     * @dataProvider installedPhpcpdProvider
     *
     * @param array<string, string> $jobArguments
     */
    public function a_phpcpd_job_on_the_abandoned_package_is_a_deprecation(string $package, array $jobArguments, bool $deprecated): void
    {
        @mkdir(self::TESTS_PATH . '/vendor/composer', 0777, true);
        file_put_contents(
            self::TESTS_PATH . '/vendor/composer/installed.json',
            (string) json_encode(['packages' => [['name' => $package, 'version' => '1.0.0']]])
        );
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_src']]])
            ->setV3Jobs(['phpcpd_src' => ['type' => 'phpcpd', 'paths' => ['src']] + $jobArguments]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec(sprintf(
            'cd %s && %s conf:check --format=json --config=%s 2>/dev/null',
            escapeshellarg(self::TESTS_PATH),
            escapeshellarg((string) realpath($this->alfil)),
            escapeshellarg((string) realpath($this->configPath))
        ), $stdout, $exitCode);
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertSame(0, $exitCode, implode("\n", $stdout));
        $this->assertIsArray($decoded);
        $expected = $deprecated ? [[
            'job' => '', 'oldKey' => 'sebastian/phpcpd', 'newKey' => 'phpcpd-next/phpcpd',
            'removalVersion' => '', 'kind' => 'package-replaced',
        ]
        ] : [];
        $this->assertSame($expected, $decoded['deprecations']);
    }
}
