<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * 4.0 removed the v2 engine. Against the compiled binary: a configuration 4.0
 * does not read (`Options`/`Tools`, a `.yml`, a PHP file that is not an array,
 * camelCase job keys) is rejected with one line, the same in every command,
 * and `hook` installs nothing. Decision table in factors-v2-removal.md.
 *
 * @group release
 */
class V2RemovalReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    private const COMMANDS = [
        'flow qa', 'flows qa', 'job ok', 'conf:check', 'hook', 'hook:run pre-commit', 'status', 'cache:clear',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $notArray = (new ConfigurationFileBuilder(''))->setBody("return 'not an array';");
        $camelCase = (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->addV3Flow('qa', ['lint'])
            ->addV3Job('lint', 'phpstan', [
                'executablePath'     => 'vendor/bin/phpstan',
                'paths'              => ['src'],
                'otherArguments'     => '--no-progress',
                'ignoreErrorsOnExit' => true,
            ]);
        file_put_contents(self::TESTS_PATH . '/alfil-v2.php', $this->v2()->buildPhp());
        file_put_contents(self::TESTS_PATH . '/githooks.yml', "hooks:\n  pre-commit: [qa]\n");
        file_put_contents(self::TESTS_PATH . '/alfil-not-array.php', $notArray->buildPhp());
        file_put_contents(self::TESTS_PATH . '/alfil-camelcase.php', $camelCase->buildPhp());
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();

        parent::tearDown();
    }

    private function v2(): ConfigurationFileBuilder
    {
        return (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->addRootKey('Options', ['execution' => 'full'])
            ->addRootKey('Tools', ['phpstan'])
            ->addRootKey('phpstan', ['executablePath' => 'vendor/bin/phpstan', 'paths' => ['src']]);
    }

    private function valid(): ConfigurationFileBuilder
    {
        return (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->addV3Flow('qa', ['ok', 'cs'])
            ->addV3Job('ok', 'custom', ['script' => 'touch ran'])
            ->addV3Job('cs', 'phpcs', ['paths' => ['src']]);
    }

    /** The file 4.0 does not read, by kind, and the one line it answers with. */
    private function rejection(string $kind): array
    {
        switch ($kind) {
            case 'v2':
                $file = self::TESTS_PATH . '/alfil-v2.php';
                return [$file, 'v2 configuration format (Options/Tools) is not supported since 4.0: '
                    . realpath($file) . ". Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading."
                ];
            case 'yaml':
                $file = self::TESTS_PATH . '/githooks.yml';
                return [$file, 'YAML configuration files are not supported since 4.0: ' . realpath($file)
                    . ". Migrate it with GitHooks 3.8 ('githooks conf:migrate') to githooks.php before upgrading."
                ];
            case 'missing':
                $file = self::TESTS_PATH . '/does-not-exist.php';
                return [$file, 'Configuration file not found: ' . realpath(self::TESTS_PATH) . '/does-not-exist.php'];
            default:
                return [self::TESTS_PATH . '/alfil-not-array.php', 'PHP configuration file does not return an array.'];
        }
    }

    /**
     * Run the binary with stderr merged; returns [exit code, trimmed output].
     * On a CI runner the binary colours its lines even without a TTY (the
     * logs render them), so the ANSI escapes are stripped: the contract under
     * test is the text.
     */
    private function invoke(string $arguments): array
    {
        $output = [];
        exec("$this->alfil $arguments 2>&1", $output, $exitCode);
        $text = (string) preg_replace('/\e\[[0-9;]*m/', '', implode("\n", $output));

        return [$exitCode, trim($text)];
    }

    /**
     * @test
     * @dataProvider rejectedConfigurations
     *
     * Rows 1–8, 10–15 and 18–35 of the decision table: the whole output is the one
     * line (`conf:check` prefixes its error marker), exit 1, in every command.
     */
    public function a_configuration_4_0_does_not_read_is_rejected_with_one_line(string $kind, string $command): void
    {
        [$file, $message] = $this->rejection($kind);

        [$exitCode, $output] = $this->invoke("$command --config=$file");

        $this->assertSame(1, $exitCode);
        $this->assertSame(($command === 'conf:check' ? '❌ ' : '') . $message, $output);
    }

    /** @return array<string, array{string, string}> */
    public function rejectedConfigurations(): array
    {
        $cases = [];
        foreach (['v2', 'yaml', 'not-array', 'missing'] as $kind) {
            foreach (self::COMMANDS as $command) {
                $cases["$kind × $command"] = [$kind, $command];
            }
        }
        return $cases;
    }

    /**
     * @test
     * @dataProvider configurationsTheLookupRejects
     *
     * Rows 36–37: without `--config`, what the lookup settles on is rejected
     * the same way, and the next location is not tried.
     *
     * @param array<string, string> $files
     * @param array{int, string}|null $hook what `hook` answers, when it is not the rejection
     */
    public function what_the_lookup_settles_on_is_rejected_the_same_way(array $files, string $message, ?array $hook): void
    {
        $this->enterSandbox($files);
        $message = str_replace('<cwd>', (string) getcwd(), $message);
        $expected = array_fill_keys(self::COMMANDS, [1, $message]);
        $expected['conf:check'] = [1, "❌ $message"];
        $expected['hook'] = $hook ?? $expected['hook'];

        $answers = [];
        foreach (self::COMMANDS as $command) {
            $answers[$command] = $this->invoke($command);
        }

        $this->assertSame($expected, $answers);
    }

    /** @return array<string, array{array<string, string>, string, array{int, string}|null}> */
    public function configurationsTheLookupRejects(): array
    {
        return [
            'v2 in .alfil/, a valid file in the root' => [
                ['.alfil/alfil.php' => $this->v2()->buildPhp(), 'alfil.php' => $this->valid()->buildPhp()],
                'v2 configuration format (Options/Tools) is not supported since 4.0: <cwd>/.alfil/alfil.php. '
                    . "Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading.",
                null,
            ],
            // Nothing to reject: `hook` still has the minimal install to offer.
            'no file in any location' => [
                [],
                'Configuration file not found. Expected alfil.php in .alfil/, in the project root or in qa/ '
                    . '(or pass --config=PATH).',
                [0, 'Hook pre-commit created'],
            ],
        ];
    }

    /**
     * @test
     *
     * Row 38: a file 4.0 does read, with an error in it. What runs, installs
     * or deletes stops at that line, before doing any of it.
     */
    public function a_configuration_with_an_error_runs_installs_and_deletes_nothing(): void
    {
        $this->enterSandbox([
            'alfil.php' => $this->valid()->setV3GlobalOptions(['processes' => 0])->buildPhp(),
            '.phpcs.cache' => 'the cache of the job',
        ]);

        $answers = [];
        foreach (['flow qa', 'flows qa', 'job ok', 'hook:run pre-commit', 'cache:clear', 'hook'] as $command) {
            $answers[$command] = $this->invoke($command);
        }

        $rejection = [1, "'processes' must be a positive integer."];
        $this->assertSame([
            'flow qa' => $rejection,
            'flows qa' => $rejection,
            'job ok' => $rejection,
            'hook:run pre-commit' => $rejection,
            'cache:clear' => $rejection,
            'hook' => [1, "❌ 'processes' must be a positive integer."],
        ], $answers);
        $this->assertSame(['.git', '.phpcs.cache', 'alfil.php'], array_values(array_diff((array) scandir('.'), ['.', '..'])));
    }

    /**
     * A repository of its own to run in, where the lookup finds the given
     * files and nothing of this project.
     *
     * @param array<string, string> $files
     */
    private function enterSandbox(array $files): void
    {
        $this->alfil = (string) realpath($this->alfil);
        $this->setUpGitSandbox();

        foreach ($files as $path => $contents) {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $contents);
        }
    }

    /** @test Row 9: the JSON form carries the rejection as its only error, no v3 blocks. */
    public function conf_check_json_carries_the_rejection_as_its_only_error(): void
    {
        [$file, $message] = $this->rejection('v2');

        $output = [];
        exec("$this->alfil conf:check --format=json --config=$file 2>/dev/null", $output, $exitCode);
        $payload = json_decode(implode("\n", $output), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            ['version' => 2, 'valid' => false, 'errors' => [$message], 'warnings' => [], 'deprecations' => []],
            $payload
        );
    }

    /** @test Row 16: a camelCase job key is an error that names the kebab-case key, one per key. */
    public function camel_case_job_keys_are_rejected_naming_the_kebab_case_key(): void
    {
        $file = self::TESTS_PATH . '/alfil-camelcase.php';

        $output = [];
        exec("$this->alfil conf:check --format=json --config=$file 2>/dev/null", $output, $exitCode);
        $payload = json_decode(implode("\n", $output), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame([false, [
            "Job 'lint': key 'executablePath' was removed in 4.0. Use 'executable-path'.",
            "Job 'lint': key 'otherArguments' was removed in 4.0. Use 'other-arguments'.",
            "Job 'lint': key 'ignoreErrorsOnExit' was removed in 4.0. Use 'ignore-errors-on-exit'.",
        ]
        ], [$payload['valid'], $payload['errors']]);
    }

    /**
     * @test
     *
     * Row 17 (the BUG-36 family): a rejected configuration installs nothing.
     * The binary runs against this repository's own wiring, where `.alfil/hooks/`
     * legitimately exists, so "nothing" is a snapshot of the scripts and of
     * `core.hooksPath` before and after.
     */
    public function hook_writes_nothing_for_a_configuration_4_0_does_not_read(): void
    {
        $snapshot = static function (): array {
            $state = ['core.hooksPath' => trim((string) shell_exec('git config core.hooksPath 2>/dev/null'))];
            foreach (['.alfil/hooks/pre-commit', '.githooks/pre-commit', '.git/hooks/pre-commit'] as $script) {
                $state[$script] = is_file($script) ? (string) file_get_contents($script) : null;
            }
            return $state;
        };
        $before = $snapshot();

        foreach (['v2', 'yaml', 'not-array'] as $kind) {
            [$file] = $this->rejection($kind);
            [$exitCode, $output] = $this->invoke("hook --config=$file");

            $this->assertSame(1, $exitCode, $kind);
            $this->assertStringNotContainsString('installed', $output, $kind);
            $this->assertSame($before, $snapshot(), "$kind: no hook script or hooksPath may be written or changed");
        }
    }
}
