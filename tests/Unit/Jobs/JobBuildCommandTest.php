<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use Tests\Unit\Windows\WindowsSandbox;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Jobs\ParallelLintJob;
use Wtyd\Alfil\Jobs\PestJob;
use Wtyd\Alfil\Jobs\PhpcbfJob;
use Wtyd\Alfil\Jobs\PhpcpdJob;
use Wtyd\Alfil\Jobs\PhpCsFixerJob;
use Wtyd\Alfil\Jobs\PhpcsJob;
use Wtyd\Alfil\Jobs\PhpmdJob;
use Wtyd\Alfil\Jobs\PhpstanJob;
use Wtyd\Alfil\Jobs\PhpunitJob;
use Wtyd\Alfil\Jobs\PintJob;
use Wtyd\Alfil\Jobs\PsalmJob;
use Wtyd\Alfil\Jobs\RectorJob;
use Wtyd\Alfil\Jobs\ScriptJob;

class JobBuildCommandTest extends UnitTestCase
{
    use WindowsSandbox;

    /** @test */
    public function phpstan_builds_correct_command()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'config'         => 'qa/phpstan.neon',
            'level'          => '8',
            'memory-limit'   => '1G',
            'no-progress'    => true,
            'paths'          => ['src'],
            'other-arguments' => '--ansi',
        ]));

        $command = $job->buildCommand();

        $this->assertStringContainsString('vendor/bin/phpstan analyse', $command);
        $this->assertStringContainsString('-c qa/phpstan.neon', $command);
        $this->assertStringContainsString('-l 8', $command);
        $this->assertStringContainsString('--memory-limit=1G', $command);
        $this->assertStringContainsString('--no-progress', $command);
        $this->assertStringContainsString('--ansi', $command);
        $this->assertStringEndsWith('src', $command);
    }

    /** @test */
    public function phpstan_uses_default_executable()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
        ]));

        $command = $job->buildCommand();

        // Auto-detection: uses vendor/bin/phpstan if it exists, otherwise phpstan
        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?phpstan analyse/', $command);
    }

    /**
     * @test
     * @dataProvider whereTheToolIs
     *
     * @param array<string, mixed> $config
     */
    public function the_executable_is_the_declared_one_then_vendor_bin_then_the_path(
        array $config,
        bool $inVendorBin,
        string $executable
    ) {
        $cwd = (string) getcwd();
        chdir($this->makeSandbox('executable'));
        if ($inVendorBin) {
            $this->write('vendor/bin/phpcs', '');
        }

        try {
            $job = new PhpcsJob(new JobConfiguration('style', 'phpcs', $config + ['paths' => ['src']]));
        } finally {
            chdir($cwd);
            $this->removeSandbox();
        }

        $this->assertSame("$executable src", $job->buildCommand());
    }

    /** @return array<string, array{array<string, mixed>, bool, string}> */
    public function whereTheToolIs(): array
    {
        return [
            'declared, and in vendor/bin'     => [['executable-path' => 'php tools/phpcs'], true, 'php tools/phpcs'],
            'not declared, and in vendor/bin' => [[], true, 'vendor/bin/phpcs'],
            'null, which declares nothing'    => [['executable-path' => null], true, 'vendor/bin/phpcs'],
            'not declared, not in vendor/bin' => [[], false, 'phpcs'],
        ];
    }

    /** @test */
    public function phpmd_builds_correct_positional_command()
    {
        $job = new PhpmdJob(new JobConfiguration('phpmd_src', 'phpmd', [
            'executable-path' => 'tools/php74/phpmd',
            'paths'          => ['src'],
            'rules'          => 'qa/phpmd-ruleset.xml',
            'exclude'        => ['vendor'],
        ]));

        $command = $job->buildCommand();

        // phpmd paths ansi rules --exclude
        $this->assertStringStartsWith('tools/php74/phpmd src ansi qa/phpmd-ruleset.xml', $command);
        $this->assertStringContainsString('--exclude "vendor"', $command);
    }

    /** @test */
    public function phpcs_builds_correct_command()
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'executable-path'   => 'tools/php74/phpcs',
            'standard'         => 'PSR12',
            'ignore'           => ['vendor', 'tools'],
            'error-severity'   => '1',
            'warning-severity' => '6',
            'paths'            => ['src'],
            'other-arguments'   => '--report=summary',
        ]));

        $command = $job->buildCommand();

        $this->assertStringStartsWith('tools/php74/phpcs', $command);
        $this->assertStringContainsString('--standard=PSR12', $command);
        $this->assertStringContainsString('--ignore=vendor,tools', $command);
        $this->assertStringContainsString('--error-severity=1', $command);
        $this->assertStringContainsString('--report=summary', $command);
        $this->assertStringEndsWith('src', $command);
    }

    /** @test */
    public function phpcbf_inherits_phpcs_and_detects_fix()
    {
        $job = new PhpcbfJob(new JobConfiguration('phpcbf_src', 'phpcbf', [
            'paths' => ['src'],
        ]));

        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?phpcbf/', $job->buildCommand());
        $this->assertTrue($job->isFixApplied(1));
        $this->assertFalse($job->isFixApplied(0));
    }

    /** @test */
    public function psalm_builds_key_value_and_boolean_args()
    {
        $job = new PsalmJob(new JobConfiguration('psalm_src', 'psalm', [
            'config'        => 'qa/psalm.xml',
            'memory-limit'  => '1G',
            'threads'       => '4',
            'no-diff'       => true,
            'paths'         => ['src', 'app'],
        ]));

        $command = $job->buildCommand();

        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?psalm/', $command);
        $this->assertStringContainsString('--config=qa/psalm.xml', $command);
        $this->assertStringContainsString('--memory-limit=1G', $command);
        $this->assertStringContainsString('--threads=4', $command);
        $this->assertStringContainsString('--no-diff', $command);
        $this->assertStringEndsWith('src app', $command);
    }

    /** @test */
    public function phpunit_builds_correct_command()
    {
        $job = new PhpunitJob(new JobConfiguration('phpunit_src', 'phpunit', [
            'config'        => 'phpunit.xml',
            'group'         => 'unit',
            'exclude-group' => 'slow',
            'log-junit'     => 'junit.xml',
            'other-arguments' => '--colors=always',
        ]));

        $command = $job->buildCommand();

        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?phpunit/', $command);
        $this->assertStringContainsString('--group unit', $command);
        $this->assertStringContainsString('--exclude-group slow', $command);
        $this->assertStringContainsString('-c phpunit.xml', $command);
        $this->assertStringContainsString('--log-junit junit.xml', $command);
        $this->assertStringContainsString('--colors=always', $command);
    }

    /** @test */
    public function parallel_lint_builds_with_repeat_excludes()
    {
        $job = new ParallelLintJob(new JobConfiguration('lint', 'parallel-lint', [
            'paths'   => ['./'],
            'exclude' => ['vendor', 'tools'],
            'other-arguments' => '--colors',
        ]));

        $command = $job->buildCommand();

        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?parallel-lint/', $command);
        $this->assertStringContainsString('--exclude vendor', $command);
        $this->assertStringContainsString('--exclude tools', $command);
        $this->assertStringContainsString('--colors', $command);
        $this->assertStringEndsWith('./', $command);
    }

    /** @test */
    public function phpcpd_builds_with_repeat_excludes()
    {
        $job = new PhpcpdJob(new JobConfiguration('cpd', 'phpcpd', [
            'paths'   => ['./'],
            'exclude' => ['vendor', 'tests'],
        ]));

        $command = $job->buildCommand();

        $this->assertMatchesRegularExpression('/^(vendor\/bin\/)?phpcpd/', $command);
        $this->assertStringContainsString('--exclude vendor', $command);
        $this->assertStringContainsString('--exclude tests', $command);
    }

    /** @test phpcpd-next keys: the ledger and the preset, ahead of the paths. */
    public function phpcpd_builds_with_the_phpcpd_next_ledger_and_preset()
    {
        $job = new PhpcpdJob(new JobConfiguration('cpd', 'phpcpd', [
            'paths'        => ['app'],
            'acknowledged' => '.phpcpd-acknowledged',
            'preset'       => 'laravel',
        ]));

        $command = $job->buildCommand();

        $this->assertStringContainsString(' --acknowledged=.phpcpd-acknowledged ', $command);
        $this->assertStringContainsString(' --preset=laravel ', $command);
        $this->assertStringEndsWith(' app', $command);
    }

    /** @test */
    public function script_job_uses_executable_path()
    {
        $job = new ScriptJob(new JobConfiguration('my_script', 'script', [
            'executable-path' => 'vendor/bin/my-tool',
            'other-arguments' => '--verbose',
        ]));

        $this->assertEquals('vendor/bin/my-tool --verbose', $job->buildCommand());
    }

    /** @test */
    public function custom_job_runs_script_verbatim()
    {
        $job = new CustomJob(new JobConfiguration('lint_js', 'custom', [
            'script' => 'npm run lint -- --fix',
        ]));

        $this->assertEquals('npm run lint -- --fix', $job->buildCommand());
    }

    /** @test */
    public function job_exposes_ignore_errors_and_fail_fast()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'ignore-errors-on-exit' => true,
            'fail-fast'           => true,
            'paths'              => ['src'],
        ]));

        $this->assertTrue($job->isIgnoreErrorsOnExit());
        $this->assertTrue($job->isFailFast());
    }

    /** @test */
    public function job_registry_creates_correct_types()
    {
        $registry = new JobRegistry();

        $this->assertTrue($registry->isSupported('phpstan'));
        $this->assertTrue($registry->isSupported('custom'));
        $this->assertTrue($registry->isSupported('php-cs-fixer'));
        $this->assertTrue($registry->isSupported('rector'));
        $this->assertTrue($registry->isSupported('pest'));
        $this->assertTrue($registry->isSupported('pint'));
        $this->assertFalse($registry->isSupported('nonexistent'));

        $job = $registry->create(new JobConfiguration('test', 'phpstan', ['paths' => ['src']]));
        $this->assertInstanceOf(PhpstanJob::class, $job);

        $job = $registry->create(new JobConfiguration('test', 'custom', ['script' => 'echo ok']));
        $this->assertInstanceOf(CustomJob::class, $job);

        $job = $registry->create(new JobConfiguration('test', 'php-cs-fixer', ['paths' => ['src']]));
        $this->assertInstanceOf(PhpCsFixerJob::class, $job);

        $job = $registry->create(new JobConfiguration('test', 'pest', ['coverage' => true]));
        $this->assertInstanceOf(PestJob::class, $job);

        $job = $registry->create(new JobConfiguration('test', 'pint', ['paths' => ['app']]));
        $this->assertInstanceOf(PintJob::class, $job);

        $job = $registry->create(new JobConfiguration('test', 'rector', ['paths' => ['src']]));
        $this->assertInstanceOf(RectorJob::class, $job);
    }

    /** @test */
    public function custom_job_with_paths_builds_structured_command()
    {
        $job = new CustomJob(new JobConfiguration('eslint_src', 'custom', [
            'executable-path' => 'eslint',
            'paths' => ['src'],
            'other-arguments' => '--fix',
        ]));

        $this->assertEquals('eslint src --fix', $job->buildCommand());
    }

    /** @test */
    public function custom_job_with_paths_and_filtered_files()
    {
        $job = new CustomJob(new JobConfiguration('eslint_src', 'custom', [
            'executable-path' => 'eslint',
            'paths' => ['src/Foo.php', 'src/Bar.php'],
            'other-arguments' => '--fix',
        ]));

        $this->assertEquals('eslint src/Foo.php src/Bar.php --fix', $job->buildCommand());
    }

    /**
     * Table 2 of factors-tools.md: with both keys, it is `paths` that decides.
     *
     * @test
     * @dataProvider customJobsWithAScript
     *
     * @param array<string, mixed> $config
     */
    public function custom_job_launches_the_executable_with_paths_and_the_script_without_them(array $config, string $command)
    {
        $job = new CustomJob(new JobConfiguration('lint', 'custom', $config + ['script' => 'sh lint.sh']));

        $this->assertSame($command, $job->buildCommand());

        $job->applyExecutablePrefix('docker exec app');

        $this->assertSame("docker exec app $command", $job->buildCommand());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public function customJobsWithAScript(): array
    {
        return [
            'executable and paths'    => [['executable-path' => 'eslint', 'paths' => ['src']], 'eslint src'],
            'executable, no paths'    => [['executable-path' => 'eslint'], 'sh lint.sh'],
            'paths and no executable' => [['paths' => ['src']], 'sh lint.sh src'],
        ];
    }

    /** @test */
    public function custom_job_without_paths_uses_script_verbatim()
    {
        $job = new CustomJob(new JobConfiguration('full_cmd', 'custom', [
            'script' => 'eslint src --fix',
        ]));

        $this->assertEquals('eslint src --fix', $job->buildCommand());
    }

    /**
     * BUG-26: in legacy mode (custom job without `paths`) `other-arguments` was
     * dropped silently, breaking the `extends` + `other-arguments` pattern (Jest
     * shards). Decision table over the three factors that shape the legacy command,
     * verifying the invariant order `prefix → script → other-arguments → cliExtra`.
     *
     * | prefix | other-args | cliExtra | expected                                       |
     * |--------|-----------|----------|------------------------------------------------|
     * | no     | no        | no       | yarn tests:ci                                  |
     * | no     | yes       | no       | yarn tests:ci --shard 1/3                       |
     * | no     | no        | yes      | yarn tests:ci --x                              |
     * | no     | yes       | yes      | yarn tests:ci --shard 1/3 --x                   |
     * | yes    | no        | no       | docker exec app yarn tests:ci                   |
     * | yes    | yes       | no       | docker exec app yarn tests:ci --shard 1/3       |
     * | yes    | no        | yes      | docker exec app yarn tests:ci --x               |
     * | yes    | yes       | yes      | docker exec app yarn tests:ci --shard 1/3 --x   |
     *
     * @test
     * @dataProvider customLegacyCommandCases
     */
    public function custom_job_legacy_command_combines_prefix_other_args_and_cli_extra(
        string $prefix,
        ?string $otherArguments,
        string $cliExtraArguments,
        string $expected
    ): void {
        $config = ['script' => 'yarn tests:ci'];
        if ($otherArguments !== null) {
            $config['other-arguments'] = $otherArguments;
        }

        $job = new CustomJob(new JobConfiguration('jest_ci_shard', 'custom', $config));
        if ($prefix !== '') {
            $job->applyExecutablePrefix($prefix);
        }
        if ($cliExtraArguments !== '') {
            $job->applyCliExtraArguments($cliExtraArguments);
        }

        $this->assertSame($expected, $job->buildCommand());
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string, 3: string}>
     */
    public function customLegacyCommandCases(): array
    {
        return [
            // prefix,             other-arguments, cliExtra, expected
            'no prefix, no other-args, no cli'    => ['', null, '', 'yarn tests:ci'],
            'no prefix, other-args, no cli'       => ['', '--shard 1/3', '', 'yarn tests:ci --shard 1/3'],
            'no prefix, no other-args, cli'       => ['', null, '--x', 'yarn tests:ci --x'],
            'no prefix, other-args, cli (order)'  => ['', '--shard 1/3', '--x', 'yarn tests:ci --shard 1/3 --x'],
            'prefix, no other-args, no cli'       => ['docker exec app', null, '', 'docker exec app yarn tests:ci'],
            'prefix, other-args, no cli'          => ['docker exec app', '--shard 1/3', '', 'docker exec app yarn tests:ci --shard 1/3'],
            'prefix, no other-args, cli'          => ['docker exec app', null, '--x', 'docker exec app yarn tests:ci --x'],
            'prefix, other-args, cli (order)'     => ['docker exec app', '--shard 1/3', '--x', 'docker exec app yarn tests:ci --shard 1/3 --x'],
        ];
    }

    /** @test */
    public function job_registry_reports_accelerable_types()
    {
        $registry = new JobRegistry();

        $this->assertTrue($registry->isAccelerable('phpstan'));
        $this->assertTrue($registry->isAccelerable('phpcs'));
        $this->assertTrue($registry->isAccelerable('phpcbf'));
        $this->assertTrue($registry->isAccelerable('phpmd'));
        $this->assertTrue($registry->isAccelerable('parallel-lint'));
        $this->assertTrue($registry->isAccelerable('psalm'));
        $this->assertTrue($registry->isAccelerable('php-cs-fixer'));
        $this->assertTrue($registry->isAccelerable('pint'));
        $this->assertTrue($registry->isAccelerable('rector'));

        $this->assertFalse($registry->isAccelerable('phpunit'));
        $this->assertFalse($registry->isAccelerable('paratest'));
        $this->assertFalse($registry->isAccelerable('pest'));
        $this->assertFalse($registry->isAccelerable('phpcpd'));
        $this->assertFalse($registry->isAccelerable('script'));
        $this->assertFalse($registry->isAccelerable('custom'));
        $this->assertFalse($registry->isAccelerable('nonexistent'));
    }

    /** @test */
    public function job_configuration_accelerable_uses_type_default()
    {
        $registry = new JobRegistry();

        $phpstanConfig = new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]);
        $this->assertTrue($phpstanConfig->isAccelerable($registry));

        $phpunitConfig = new JobConfiguration('tests', 'phpunit', []);
        $this->assertFalse($phpunitConfig->isAccelerable($registry));

        $customConfig = new JobConfiguration('lint', 'custom', ['script' => 'echo ok']);
        $this->assertFalse($customConfig->isAccelerable($registry));
    }

    /** @test */
    public function job_configuration_accelerable_explicit_overrides_default()
    {
        $registry = new JobRegistry();

        $phpstanDisabled = new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
            'accelerable' => false,
        ]);
        $this->assertFalse($phpstanDisabled->isAccelerable($registry));

        $customEnabled = new JobConfiguration('lint', 'custom', [
            'executable-path' => 'eslint',
            'paths' => ['src'],
            'accelerable' => true,
        ]);
        $this->assertTrue($customEnabled->isAccelerable($registry));
    }

    /** @test */
    public function job_configuration_with_paths_returns_new_instance()
    {
        $original = new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src'], 'level' => 0]);
        $modified = $original->withPaths(['src/Foo.php', 'src/Bar.php']);

        $this->assertEquals(['src'], $original->getPaths());
        $this->assertEquals(['src/Foo.php', 'src/Bar.php'], $modified->getPaths());
        $this->assertNotSame($original, $modified);
    }

    /**
     * @test
     * @dataProvider theCommandOfEveryType
     *
     * The prefix, the executable and the `other-arguments`. A type that builds
     * its command by itself can leave any of them out.
     *
     * @param string[] $paths
     */
    public function every_type_puts_the_common_keys_in_its_command(string $type, array $paths, string $command)
    {
        $job = (new JobRegistry())->create(new JobConfiguration('test', $type, [
            'executable-path' => 'bin/tool',
            'other-arguments' => '--verbose',
            'paths'           => $paths,
        ]));
        $job->applyExecutablePrefix('docker exec app');

        $this->assertSame("docker exec app bin/tool $command", $job->buildCommand());
    }

    /** @return array<string, array{string, string[], string}> */
    public function theCommandOfEveryType(): array
    {
        $commands = [
            'phpstan'       => [['src'], 'analyse --verbose src'],
            'phpmd'         => [['src'], 'src ansi cleancode,codesize,design,naming,unusedcode --verbose'],
            'phpcs'         => [['src'], '--verbose src'],
            'phpcbf'        => [['src'], '--verbose src'],
            'phpunit'       => [[], '--verbose'],
            'paratest'      => [[], '--verbose'],
            'pest'          => [['tests'], '--verbose tests'],
            'psalm'         => [['src'], '--verbose src'],
            'parallel-lint' => [['src'], '--verbose src'],
            'phpcpd'        => [['src'], '--verbose src'],
            'php-cs-fixer'  => [['src'], 'fix --verbose src'],
            'pint'          => [['src'], '--verbose src'],
            'rector'        => [['src'], 'process --verbose src'],
            'script'        => [[], '--verbose'],
            'custom'        => [['src'], 'src --verbose'],
        ];
        $rows = [];
        // From the registry: a new type is a row that fails until it is in the table.
        foreach (array_diff((new JobRegistry())->supportedTypes(), ['commit-msg']) as $type) {
            $rows[$type] = array_merge([$type], $commands[$type] ?? [[], 'not in the table']);
        }

        return $rows;
    }

    /**
     * That the flag exists in the tool is for ToolFlagsExistTest.
     *
     * @test
     * @dataProvider keysOfATool
     *
     * @param array<string, mixed> $keys
     */
    public function each_key_reaches_the_tool_with_its_flag(string $type, array $keys, string $arguments)
    {
        $job = (new JobRegistry())->create(new JobConfiguration('test', $type, [
            'executable-path' => 'bin/tool',
            'paths'           => ['src'],
        ] + $keys));

        $this->assertSame("bin/tool $arguments", $job->buildCommand());
    }

    /**
     * The keys that are in no other test of the commands.
     *
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public function keysOfATool(): array
    {
        return [
            'phpcs, warning-severity' => ['phpcs', ['warning-severity' => 5], '--warning-severity=5 src'],
            'phpcs, cache'            => ['phpcs', ['cache' => true], '--cache src'],
            'phpcs, no-cache'         => ['phpcs', ['no-cache' => true], '--no-cache src'],
            'phpmd, baseline-file'    => ['phpmd', ['rules' => 'design', 'baseline-file' => 'base.xml'], 'src ansi design --baseline-file=base.xml'],
            'phpmd, cache-strategy'   => ['phpmd', ['rules' => 'design', 'cache-strategy' => 'content'], 'src ansi design --cache-strategy=content'],
            'phpunit, filter'         => ['phpunit', ['filter' => 'testA'], '--filter testA'],
            'phpunit, configuration'  => ['phpunit', ['configuration' => 'phpunit.xml'], '-c phpunit.xml'],
            'paratest, group'         => ['paratest', ['group' => 'unit'], '--group unit'],
            'paratest, exclude-group' => ['paratest', ['exclude-group' => 'slow'], '--exclude-group slow'],
            'paratest, config'        => ['paratest', ['config' => 'phpunit.xml'], '-c phpunit.xml'],
            'paratest, log-junit'     => ['paratest', ['log-junit' => 'junit.xml'], '--log-junit junit.xml'],
            'pest, configuration'     => ['pest', ['configuration' => 'phpunit.xml'], '-c phpunit.xml src'],
            'pest, group'             => ['pest', ['group' => 'unit'], '--group unit src'],
            'pest, exclude-group'     => ['pest', ['exclude-group' => 'slow'], '--exclude-group slow src'],
            'psalm, output-format'    => ['psalm', ['output-format' => 'compact'], '--output-format=compact src'],
            'psalm, plugin'           => ['psalm', ['plugin' => 'plugin.php'], '--plugin=plugin.php src'],
            'psalm, use-baseline'     => ['psalm', ['use-baseline' => 'base.xml'], '--use-baseline=base.xml src'],
            'psalm, report'           => ['psalm', ['report' => 'psalm.sarif'], '--report=psalm.sarif src'],
            'pint, preset'            => ['pint', ['preset' => 'psr12'], '--preset=psr12 src'],
        ];
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpstan_command()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan analyse', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpcs_command()
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'executable-path' => 'vendor/bin/phpcs',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpcs', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpcbf_command()
    {
        $job = new PhpcbfJob(new JobConfiguration('phpcbf_src', 'phpcbf', [
            'executable-path' => 'vendor/bin/phpcbf',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpcbf', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpmd_command()
    {
        $job = new PhpmdJob(new JobConfiguration('phpmd_src', 'phpmd', [
            'executable-path' => 'vendor/bin/phpmd',
            'paths'          => ['src'],
            'rules'          => 'cleancode',
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpmd', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpunit_command()
    {
        $job = new PhpunitJob(new JobConfiguration('phpunit', 'phpunit', [
            'executable-path' => 'vendor/bin/phpunit',
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpunit', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_psalm_command()
    {
        $job = new PsalmJob(new JobConfiguration('psalm_src', 'psalm', [
            'executable-path' => 'vendor/bin/psalm',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('sail exec app');

        $this->assertStringStartsWith('sail exec app vendor/bin/psalm', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_parallel_lint_command()
    {
        $job = new ParallelLintJob(new JobConfiguration('lint', 'parallel-lint', [
            'executable-path' => 'vendor/bin/parallel-lint',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/parallel-lint', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_phpcpd_command()
    {
        $job = new PhpcpdJob(new JobConfiguration('cpd', 'phpcpd', [
            'executable-path' => 'vendor/bin/phpcpd',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpcpd', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_script_job_command()
    {
        $job = new ScriptJob(new JobConfiguration('my_script', 'script', [
            'executable-path' => 'vendor/bin/my-tool',
            'other-arguments' => '--verbose',
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertEquals('docker exec -i app vendor/bin/my-tool --verbose', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_custom_job_structured_mode()
    {
        $job = new CustomJob(new JobConfiguration('eslint_src', 'custom', [
            'executable-path' => 'eslint',
            'paths'          => ['src'],
            'other-arguments' => '--fix',
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertEquals('docker exec -i app eslint src --fix', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_custom_job_legacy_mode()
    {
        $job = new CustomJob(new JobConfiguration('lint_js', 'custom', [
            'script' => 'npm run lint -- --fix',
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertEquals('docker exec -i app npm run lint -- --fix', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_php_cs_fixer_command()
    {
        $job = new PhpCsFixerJob(new JobConfiguration('fixer_src', 'php-cs-fixer', [
            'executable-path' => 'vendor/bin/php-cs-fixer',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/php-cs-fixer fix', $job->buildCommand());
    }

    /** @test */
    public function executable_prefix_is_prepended_to_rector_command()
    {
        $job = new RectorJob(new JobConfiguration('rector_src', 'rector', [
            'executable-path' => 'vendor/bin/rector',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/rector process', $job->buildCommand());
    }

    /** @test */
    public function empty_executable_prefix_does_not_alter_command()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));

        $commandBefore = $job->buildCommand();
        $job->applyExecutablePrefix('');

        $this->assertEquals($commandBefore, $job->buildCommand());
    }

    /** @test */
    public function cli_extra_arguments_are_appended_to_command()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));
        $job->applyCliExtraArguments('--memory-limit=2G');

        $command = $job->buildCommand();

        $this->assertStringContainsString('--memory-limit=2G', $command);
        $this->assertStringEndsWith('src', $command);
    }

    /** @test */
    public function cli_extra_arguments_are_placed_after_other_arguments()
    {
        $job = new PhpunitJob(new JobConfiguration('phpunit', 'phpunit', [
            'executable-path'  => 'vendor/bin/phpunit',
            'other-arguments'  => '--colors=always',
        ]));
        $job->applyCliExtraArguments('--filter=testFoo');

        $command = $job->buildCommand();

        $colorsPos = strpos($command, '--colors=always');
        $filterPos = strpos($command, '--filter=testFoo');

        $this->assertNotFalse($colorsPos);
        $this->assertNotFalse($filterPos);
        $this->assertGreaterThan($colorsPos, $filterPos);
    }

    /** @test */
    public function cli_extra_arguments_with_multiple_args()
    {
        $job = new PhpunitJob(new JobConfiguration('phpunit', 'phpunit', [
            'executable-path' => 'vendor/bin/phpunit',
        ]));
        $job->applyCliExtraArguments('--filter=testFoo --testdox');

        $command = $job->buildCommand();

        $this->assertStringContainsString('--filter=testFoo', $command);
        $this->assertStringContainsString('--testdox', $command);
    }

    /**
     * One row per type in the registry: one that builds its command by itself,
     * now or later, must not leave the arguments behind.
     *
     * @test
     * @dataProvider typesThatLaunchATool
     */
    public function every_type_of_job_passes_on_the_cli_extra_arguments(string $type)
    {
        $job = (new JobRegistry())->create(new JobConfiguration('job', $type, [
            'executable-path' => 'tool',
            'paths'           => ['src'],
        ]));
        $without = $job->buildCommand();
        $job->applyCliExtraArguments("'--filter=A|B' plain");

        $parts = explode(" '--filter=A|B' plain", $job->buildCommand());

        $this->assertCount(2, $parts, 'once, and together');
        $this->assertSame($without, implode('', $parts));
    }

    /** @return array<string, array{0: string}> */
    public function typesThatLaunchATool(): array
    {
        $cases = [];
        foreach ((new JobRegistry())->supportedTypes() as $type) {
            // `commit-msg` validates in this process: there is no command.
            if ($type !== 'commit-msg') {
                $cases[$type] = [$type];
            }
        }
        return $cases;
    }

    /** @test */
    public function empty_cli_extra_arguments_do_not_alter_command()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));

        $commandBefore = $job->buildCommand();
        $job->applyCliExtraArguments('');

        $this->assertEquals($commandBefore, $job->buildCommand());
    }

    /** @test */
    public function cli_extra_arguments_work_with_custom_job_script_mode()
    {
        $job = new CustomJob(new JobConfiguration('audit', 'custom', [
            'script' => 'composer audit',
        ]));
        $job->applyCliExtraArguments('--format=json');

        $this->assertEquals('composer audit --format=json', $job->buildCommand());
    }

    /** @test */
    public function cli_extra_arguments_work_with_custom_job_structured_mode()
    {
        $job = new CustomJob(new JobConfiguration('eslint', 'custom', [
            'executable-path' => 'eslint',
            'paths'          => ['src'],
            'other-arguments' => '--fix',
        ]));
        $job->applyCliExtraArguments('--max-warnings=0');

        $command = $job->buildCommand();

        // Custom structured: executable paths otherArguments cliExtraArgs
        $this->assertEquals('eslint src --fix --max-warnings=0', $command);
    }

    /** @test */
    public function cli_extra_arguments_combine_with_executable_prefix()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');
        $job->applyCliExtraArguments('--memory-limit=2G');

        $command = $job->buildCommand();

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan', $command);
        $this->assertStringContainsString('--memory-limit=2G', $command);
    }
}
