<?php

declare(strict_types=1);

namespace Tests\Integration\Configuration;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;
use Tests\Utils\ConfigurationFileBuilder;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;

/**
 * How `alfil.local.php` merges over the shared file, by kind of value and with
 * jobs that inherit. Decision table: factors-local-override.md. The attributes
 * of the entries of a flow have their own tests beside this one.
 */
class LocalOverrideMergeTest extends TestCase
{
    private const SHARED = [
        'hooks' => ['pre-commit' => ['style_bin', 'lint']],
        'flows' => [
            'options' => [
                'processes'         => 4,
                'fail-fast'         => true,
                'executable-prefix' => 'docker exec app',
                'history-size'      => 5,
                'reports'           => ['json' => 'qa.json'],
            ],
            'qa' => ['jobs' => ['lint', 'style', 'style_tests']],
        ],
        'jobs' => [
            'lint'        => ['type' => 'parallel-lint', 'paths' => ['src'], 'memory' => ['warn-above' => 800]],
            'style'       => ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => ['src', 'app'], 'timeout' => 60],
            'style_tests' => ['extends' => 'style', 'paths' => ['tests']],
            'style_docs'  => ['extends' => 'style', 'standard' => 'PSR1'],
            'style_bin'   => ['type' => 'phpcs', 'paths' => ['bin'], 'memory' => 300],
        ],
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/alfil_local_override_' . uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("$this->directory/*") ?: []);
        rmdir($this->directory);
    }

    /**
     * @test
     * @dataProvider overrides
     *
     * The two readings are compared whole: a row fails too when the override
     * changes something it does not mention.
     * @param array<string, mixed> $override
     * @param array<string, mixed> $written what someone would change in the shared file to get the same, by path
     */
    public function it_reads_the_same_as_with_the_override_written_into_the_shared_file(
        array $override,
        array $written
    ): void {
        $single = self::SHARED;
        foreach ($written as $path => $value) {
            Arr::set($single, $path, $value);
        }

        $this->assertSame(
            var_export($this->read($single, []), true),
            var_export($this->read(self::SHARED, $override), true)
        );
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public function overrides(): array
    {
        return [
            'falsy values are values' => [
                ['flows' => ['options' => ['fail-fast' => false, 'executable-prefix' => '', 'history-size' => 0]]],
                [
                    'flows.options.fail-fast' => false,
                    'flows.options.executable-prefix' => '',
                    'flows.options.history-size' => 0,
                ],
            ],
            'null is a value too' => [
                ['jobs' => ['style' => ['timeout' => null, 'executable-prefix' => null]]],
                ['jobs.style.timeout' => null, 'jobs.style.executable-prefix' => null],
            ],
            'a map gains the keys it lacks' => [
                ['flows' => ['options' => ['reports' => ['junit' => 'qa.xml']]]],
                ['flows.options.reports' => ['json' => 'qa.json', 'junit' => 'qa.xml']],
            ],
            'a number takes the place of a map' => [
                ['jobs' => ['lint' => ['memory' => 500]]],
                ['jobs.lint.memory' => 500],
            ],
            'a map takes the place of a number' => [
                ['jobs' => ['style_bin' => ['memory' => ['fail-above' => 900]]]],
                ['jobs.style_bin.memory' => ['fail-above' => 900]],
            ],
            'a list goes by position: what it does not reach stays' => [
                ['hooks' => ['pre-commit' => ['style']], 'flows' => ['qa' => ['jobs' => [1 => 'style_docs']]]],
                ['hooks.pre-commit' => ['style', 'lint'], 'flows.qa.jobs' => ['lint', 'style_docs', 'style_tests']],
            ],
            'an empty list empties nothing' => [
                ['hooks' => ['pre-commit' => []], 'flows' => ['qa' => ['jobs' => []]], 'jobs' => ['lint' => ['paths' => []]]],
                [],
            ],
            'an event, a flow and a job of its own' => [
                [
                    'hooks' => ['pre-push' => ['quick']],
                    'flows' => ['quick' => ['jobs' => ['smoke']]],
                    'jobs'  => ['smoke' => ['type' => 'custom', 'script' => 'true']],
                ],
                [
                    'hooks.pre-push' => ['quick'],
                    'flows.quick'    => ['jobs' => ['smoke']],
                    'jobs.smoke'     => ['type' => 'custom', 'script' => 'true'],
                ],
            ],
            'inheritance: a key of the parent, which one child had changed' => [
                ['jobs' => ['style' => ['standard' => 'PSR2']]],
                ['jobs.style.standard' => 'PSR2'],
            ],
            'inheritance: a list of the parent' => [
                ['jobs' => ['style' => ['paths' => ['lib']]]],
                ['jobs.style.paths' => ['lib', 'app']],
            ],
            'inheritance: a list that a child did not write, whole' => [
                ['jobs' => ['style_docs' => ['paths' => ['docs']]]],
                ['jobs.style_docs.paths' => ['docs']],
            ],
            'inheritance: a job gets a parent' => [
                ['jobs' => ['style_bin' => ['extends' => 'style']]],
                ['jobs.style_bin.extends' => 'style'],
            ],
            'inheritance: a job changes parent' => [
                ['jobs' => ['style_tests' => ['extends' => 'style_docs']]],
                ['jobs.style_tests.extends' => 'style_docs'],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider overridesThatDoNotFit
     *
     * The shared file has nothing wrong: what is validated is the result.
     *
     * @param array<string, mixed> $override
     * @param string[] $errors
     */
    public function it_validates_the_two_files_as_one(array $override, array $errors): void
    {
        $this->assertSame([], $this->read(self::SHARED, [])->getValidation()->getErrors());

        $this->assertSame($errors, $this->read(self::SHARED, $override)->getValidation()->getErrors());
    }

    /** @return array<string, array{array<string, mixed>, string[]}> */
    public function overridesThatDoNotFit(): array
    {
        return [
            'a shorter list repeats what it does not reach' => [
                ['flows' => ['qa' => ['jobs' => ['style_tests']]]],
                ["Flow 'qa': job 'style_tests' is declared more than once."],
            ],
            'a limit under the one of the shared file' => [
                ['jobs' => ['lint' => ['memory' => ['fail-above' => 700]]]],
                ["Job 'lint': 'warn-above' (800) must be less than 'fail-above' (700) in 'memory'."],
            ],
            'a flow with the name of a job' => [
                ['flows' => ['style' => ['jobs' => ['lint']]]],
                ["name 'style' is declared as both job and flow."],
            ],
            'null instead of a job' => [
                ['jobs' => ['style_bin' => null]],
                ["Job 'style_bin' must be an array."],
            ],
            'null instead of the refs of an event' => [
                ['hooks' => ['pre-commit' => null]],
                ["Hook 'pre-commit' must reference a non-empty array of flows or jobs."],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $shared
     * @param array<string, mixed> $override
     */
    private function read(array $shared, array $override): ConfigurationResult
    {
        $builder = new ConfigurationFileBuilder($this->directory);
        $builder->setName('alfil.php')->setV3Config($shared)->buildInFileSystem();
        $builder->setName('alfil.local.php')->setV3Config($override)->buildInFileSystem();

        return (new ConfigurationParser($this->directory))->parse();
    }
}
