<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * Release tests for the `executable-prefix` option introduced in 3.1 and
 * extended by BUG-20 (per-key cascade from `flows.options` when a flow
 * declares its own `options:` block).
 *
 * @group release
 */
class ExecutablePrefixReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /** @test */
    public function executable_prefix_is_prepended_to_command(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['executable-prefix' => '/bin/echo PREFIX'])
            ->setV3Flows(['qa' => ['jobs' => ['my_job']]])
            ->setV3Jobs([
                'my_job' => [
                    'type' => 'custom',
                    'executable-path' => 'original-command',
                    'paths' => ['src'],
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('PREFIX original-command', $this->getActualOutput());
    }

    /** @test */
    public function per_job_executable_prefix_overrides_global(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['executable-prefix' => '/bin/echo GLOBAL'])
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => [
                    'type' => 'custom',
                    'executable-path' => 'tool-a',
                    'paths' => ['src'],
                ],
                'job_b' => [
                    'type' => 'custom',
                    'executable-path' => 'tool-b',
                    'paths' => ['src'],
                    'executable-prefix' => '/bin/echo LOCAL',
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('GLOBAL tool-a', $output);
        $this->assertStringContainsString('LOCAL tool-b', $output);
    }

    /** @test */
    public function per_job_null_prefix_opts_out_of_global(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['executable-prefix' => '/bin/echo GLOBAL'])
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                ],
                'job_b' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                    'executable-prefix' => null,
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('GLOBAL /bin/echo', $output);
        $this->assertMatchesRegularExpression('/job_b.*\n\s+\/bin\/echo src/', $output);
    }

    /** @test */
    public function per_job_empty_prefix_opts_out_of_global(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['executable-prefix' => '/bin/echo GLOBAL'])
            ->setV3Flows(['qa' => ['jobs' => ['job_a', 'job_b']]])
            ->setV3Jobs([
                'job_a' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                ],
                'job_b' => [
                    'type' => 'custom',
                    'executable-path' => '/bin/echo',
                    'paths' => ['src'],
                    'executable-prefix' => '',
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --dry-run --config=$this->configPath 2>&1", $exitCode);

        $this->assertEquals(0, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString('GLOBAL /bin/echo', $output);
        $this->assertMatchesRegularExpression('/job_b.*\n\s+\/bin\/echo src/', $output);
    }

    /**
     * @test
     * @dataProvider whoRunsTheJobs
     *
     * Decision table: factors-executable-prefix.md. The prefix signs for the
     * job it runs, so this reads what has run and not the command announced,
     * which `hook:run` does not even print.
     *
     * @param string[] $commands
     * @param array<string, ?string> $signatures what each job leaves => who signs for it, null for nobody
     */
    public function a_job_runs_behind_the_nearest_prefix_whoever_runs_it(array $commands, array $signatures): void
    {
        $this->declareAPrefixAtEveryLevel();

        foreach ($commands as $command) {
            exec("$this->alfil $command 2>/dev/null");
        }

        $ran = array_fill_keys(glob('*.ran'), null);
        foreach (file('signatures.log', FILE_IGNORE_NEW_LINES) as $line) {
            [$signature, $marker] = explode(' ', $line);
            $ran[$marker] = $signature;
        }
        $this->assertSame($signatures, $ran);
    }

    /** @return array<string, array{string[], array<string, ?string>}> */
    public function whoRunsTheJobs(): array
    {
        $inTheFlow = ['empty.ran' => null, 'nil.ran' => null, 'own.ran' => 'JOB', 'silent.ran' => 'FLOW'];
        $outOfTheFlow = array_merge($inTheFlow, ['silent.ran' => 'GLOBAL']);

        return [
            'the flow' => [['flow qa'], $inTheFlow],
            'a flow that opts out' => [['flow bare'], ['own.ran' => 'JOB', 'silent.ran' => null]],
            'two flows, whose options do not count' => [['flows qa bare'], $outOfTheFlow],
            'the job' => [['job empty', 'job nil', 'job own', 'job silent'], $outOfTheFlow],
            'a hook that points at the flow' => [['hook:run pre-commit'], $inTheFlow],
            'a hook that points at the jobs' => [['hook:run pre-push'], $outOfTheFlow],
        ];
    }

    /**
     * @test
     * The same job can get another prefix in each flow, so its command is shown
     * bare; the global prefix goes with the options.
     */
    public function conf_check_shows_the_commands_without_the_prefix(): void
    {
        $this->declareAPrefixAtEveryLevel();

        exec("$this->alfil conf:check --format=json 2>/dev/null", $stdout);

        $payload = json_decode(implode("\n", $stdout), true);
        $this->assertSame('sh sign.sh GLOBAL', $payload['options']['executablePrefix']);
        $this->assertSame([
            'empty'  => 'touch empty.ran',
            'nil'    => 'touch nil.ran',
            'own'    => 'touch own.ran',
            'silent' => 'touch silent.ran',
        ], array_column($payload['jobs'], 'command', 'name'));
    }

    /** One job for each thing a job can say about its prefix; `silent` is the one that says nothing. */
    private function declareAPrefixAtEveryLevel(): void
    {
        $this->alfil = (string) realpath($this->alfil);
        $this->setUpGitSandbox();

        file_put_contents('sign.sh', "echo \"\$1 \$3\" >> signatures.log\nshift\nexec \"\$@\"\n");
        touch('signatures.log');
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa'], 'pre-push' => ['empty', 'nil', 'own', 'silent']])
            ->setV3GlobalOptions(['executable-prefix' => 'sh sign.sh GLOBAL'])
            ->addV3Flow('qa', ['empty', 'nil', 'own', 'silent'], ['executable-prefix' => 'sh sign.sh FLOW'])
            ->addV3Flow('bare', ['own', 'silent'], ['executable-prefix' => ''])
            ->addV3Job('empty', 'custom', ['script' => 'touch empty.ran', 'executable-prefix' => ''])
            ->addV3Job('nil', 'custom', ['script' => 'touch nil.ran', 'executable-prefix' => null])
            ->addV3Job('own', 'custom', ['script' => 'touch own.ran', 'executable-prefix' => 'sh sign.sh JOB'])
            ->addV3Job('silent', 'custom', ['script' => 'touch silent.ran']);
        file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php());
    }

    /**
     * BUG-20 (3.4) — `executable-prefix` declared at `flows.options` must
     * cascade per-key when a flow declares its own `options:` block to
     * override an unrelated key. Prior to the fix, declaring any per-flow
     * `options:` silently dropped the global value.
     *
     * @test
     */
    public function phar_cascades_executable_prefix_per_key_when_flow_declares_options(): void
    {
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['executable-prefix' => 'echo PREFIX_HIT'])
            ->addV3Flow('qa', ['noop_job'], ['fail-fast' => true])
            ->addV3Job('noop_job', 'custom', ['executable-path' => 'true', 'paths' => ['.']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildPhp());

        passthru(
            sprintf(
                '%s flow qa --dry-run --format=json --config=%s 2>/dev/null',
                $this->alfil,
                $this->configPath
            ),
            $exitCode
        );

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $command = (string) ($decoded['jobs'][0]['command'] ?? '');
        $this->assertStringStartsWith(
            'echo PREFIX_HIT ',
            $command,
            'Global executable-prefix must cascade per-key when flow declares an options block'
        );
    }

    /**
     * A prefix written as a list of words was taken for "none": the job ran
     * without its own prefix and without the global one, and conf:check
     * called the file valid. I4 of factors-executable-prefix.md.
     *
     * @test
     */
    public function phar_rejects_a_job_prefix_that_is_not_a_string_and_runs_nothing(): void
    {
        $ran = self::TESTS_PATH . '/listed.ran';
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->setV3GlobalOptions(['executable-prefix' => 'env'])
            ->addV3Flow('qa', ['listed'])
            ->addV3Job('listed', 'custom', ['script' => "touch $ran", 'executable-prefix' => ['docker', 'exec', 'app']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildPhp());

        exec("$this->alfil conf:check --format=json --config=$this->configPath 2>/dev/null", $stdout, $checkExit);
        exec("$this->alfil flow qa --config=$this->configPath 2>&1", $flowOutput, $flowExit);

        $payload = json_decode(implode("\n", $stdout), true);
        $this->assertIsArray($payload, implode("\n", $stdout));
        $this->assertSame(["Job 'listed': 'executable-prefix' must be a string or null."], $payload['errors']);
        $this->assertSame([false, 1], [$payload['valid'], $checkExit]);
        $this->assertSame(1, $flowExit, implode("\n", $flowOutput));
        $this->assertFileDoesNotExist($ran);
    }
}
