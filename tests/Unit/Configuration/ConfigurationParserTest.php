<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\Exception\UnsupportedConfigurationFormatException;

class ConfigurationParserTest extends UnitTestCase
{
    private string $fixturesPath;

    protected function setUp(): void
    {
        $this->fixturesPath = sys_get_temp_dir() . '/githooks_config_test_' . uniqid();
        mkdir($this->fixturesPath, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->fixturesPath);
    }

    private function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->removeTree("$path/$entry");
            }
            rmdir($path);
            return;
        }
        @unlink($path);
    }

    /** @test */
    public function it_names_the_expected_locations_when_no_configuration_file_is_found()
    {
        $parser = new ConfigurationParser($this->fixturesPath);

        $this->expectException(\Wtyd\Alfil\Configuration\Exception\ConfigurationFileNotFoundException::class);
        $this->expectExceptionMessage(
            'Configuration file not found. Expected alfil.php in .alfil/, in the project root or in qa/ '
            . '(or pass --config=PATH).'
        );

        $parser->parse();
    }

    /** @test `.alfil/` is the new directory: only the new file name is looked up in it. */
    public function it_does_not_look_up_the_legacy_name_inside_the_alfil_directory()
    {
        mkdir($this->fixturesPath . '/.alfil');
        file_put_contents($this->fixturesPath . '/.alfil/githooks.php', "<?php return ['jobs' => []];");

        $this->expectException(\Wtyd\Alfil\Configuration\Exception\ConfigurationFileNotFoundException::class);

        (new ConfigurationParser($this->fixturesPath))->parse();
    }

    /**
     * @test
     * @dataProvider unsupportedConfigurationProvider
     *
     * A file that exists but is in a shape 4.0 does not read: one exception,
     * a AlfilExceptionInterface so every command reports it in one line and
     * exits 1, naming the file and the way out. The v2 guard fires on the pure
     * v2 shape (Options and/or Tools, no v3 section); YAML is rejected on the
     * extension alone, before anything is read.
     */
    public function it_rejects_unsupported_configuration_files(
        string $fileName,
        string $content,
        string $expectedMessage
    ): void {
        $path = $this->fixturesPath . '/' . $fileName;
        file_put_contents($path, $content);
        $parser = new ConfigurationParser($this->fixturesPath);

        try {
            $parser->parse($fileName);
            $this->fail('the configuration should have been rejected');
        } catch (UnsupportedConfigurationFormatException $e) {
            $this->assertSamePath(str_replace('<path>', $path, $expectedMessage), $e->getMessage());
        }
    }

    public function unsupportedConfigurationProvider(): array
    {
        $v2 = "v2 configuration format (Options/Tools) is not supported since 4.0: <path>. "
            . "Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading.";
        $yaml = "YAML configuration files are not supported since 4.0: <path>. "
            . "Migrate it with GitHooks 3.8 ('githooks conf:migrate') to githooks.php before upgrading.";

        return [
            'v2: Options and Tools' => [
                'githooks.php',
                "<?php return ['Options' => ['execution' => 'full'], 'Tools' => ['phpstan']];",
                $v2,
            ],
            'v2: Tools only' => ['githooks.php', "<?php return ['Tools' => ['phpstan']];", $v2],
            'v2: Options only' => ['githooks.php', "<?php return ['Options' => ['processes' => 2]];", $v2],
            'yaml: not even parsed' => ['githooks.yml', "this is: [not yaml at all", $yaml],
            'yaml: long extension' => ['githooks.yaml', "Tools:\n  - phpstan\n", $yaml],
            'unknown extension' => [
                'githooks.json',
                '{"jobs": {}}',
                "Unsupported configuration file type '.json': <path>. Expected a .php file.",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider v3LookalikesProvider
     *
     * Anything that declares a v3 section is parsed as v3 and the stray keys
     * are reported as unknown — including a v2-looking .local.php on top of a
     * v3 main file, because the guard runs before the override merges in.
     */
    public function it_parses_as_v3_when_any_v3_section_is_present(
        string $main,
        ?string $local,
        string $strayKey
    ): void {
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        if ($local !== null) {
            file_put_contents($this->fixturesPath . '/alfil.local.php', $local);
        }

        $result = (new ConfigurationParser($this->fixturesPath))->parse();

        $this->assertStringContainsString(
            "Unknown top-level key '$strayKey'",
            implode("\n", $result->getValidation()->getWarnings())
        );
    }

    public function v3LookalikesProvider(): array
    {
        $jobs = "'jobs' => ['phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']]]";

        return [
            'Options next to jobs' => ["<?php return ['Options' => ['execution' => 'full'], $jobs];", null, 'Options'],
            'lowercase options at the root is not v2' => ["<?php return ['options' => [], $jobs];", null, 'options'],
            'v2 keys only in the local override' => [
                "<?php return [$jobs];",
                "<?php return ['Options' => ['execution' => 'full']];",
                'Options',
            ],
        ];
    }

    /** @test The default lookup prefers alfil.php over a .yml left behind by 3.x. */
    public function it_prefers_alfil_php_over_a_leftover_yml(): void
    {
        file_put_contents(
            $this->fixturesPath . '/alfil.php',
            "<?php return ['jobs' => ['phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']]]];"
        );
        file_put_contents($this->fixturesPath . '/githooks.yml', "Tools:\n  - phpstan\n");

        $result = (new ConfigurationParser($this->fixturesPath))->parse();

        $this->assertSame($this->fixturesPath . '/alfil.php', $result->getFilePath());
    }

    /** @test The default lookup also finds qa/alfil.php. */
    public function it_finds_the_configuration_file_in_the_qa_directory(): void
    {
        mkdir($this->fixturesPath . '/qa');
        file_put_contents(
            $this->fixturesPath . '/qa/alfil.php',
            "<?php return ['jobs' => ['phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']]]];"
        );

        try {
            $result = (new ConfigurationParser($this->fixturesPath))->parse();

            $this->assertSame($this->fixturesPath . '/qa/alfil.php', $result->getFilePath());
        } finally {
            unlink($this->fixturesPath . '/qa/alfil.php');
            rmdir($this->fixturesPath . '/qa');
        }
    }

    /**
     * @test
     * @dataProvider configurationFileNameProvider
     *
     * Factor table A (4.0 rename): which file the lookup picks between
     * alfil.php and the pre-4.0 githooks.php, in the root or in qa/, with or
     * without --config, and how a .local.php of either name pairs with it.
     * The new name wins over the location; githooks.php still works with a
     * config-file-rename deprecation, but only when the lookup fell back to it
     * (an explicit --config is the user's choice).
     *
     * @param array<string, string> $files relative path => content
     * @param string[] $expectedWarnings substrings, in order
     */
    public function it_resolves_the_configuration_file_name(
        array $files,
        string $configArg,
        string $expectedFile,
        bool $expectDeprecation,
        array $expectedWarnings,
        ?string $expectedLocal
    ): void {
        @mkdir($this->fixturesPath . '/qa');
        foreach ($files as $relative => $content) {
            // A key ending in a slash is a directory; any other, a file under its parents.
            if (substr($relative, -1) === '/') {
                mkdir("$this->fixturesPath/$relative", 0755, true);
                continue;
            }
            @mkdir(dirname("$this->fixturesPath/$relative"), 0755, true);
            file_put_contents("$this->fixturesPath/$relative", $content);
        }

        $result = (new ConfigurationParser($this->fixturesPath))->parse($configArg);

        $this->assertSamePath("$this->fixturesPath/$expectedFile", $result->getFilePath());
        $this->assertSame(
            $expectedLocal === null ? null : "$this->fixturesPath/$expectedLocal",
            $result->getLocalFilePath()
        );

        $deprecations = array_map(function ($d) {
            return $d->toArray();
        }, $result->getValidation()->getDeprecations());
        $this->assertSame($expectDeprecation ? [[
            'job' => '',
            'oldKey' => 'githooks.php',
            'newKey' => 'alfil.php',
            'removalVersion' => '5.0',
            'kind' => 'config-file-rename',
        ]
        ] : [], $deprecations);

        $warnings = array_values(array_filter($result->getValidation()->getWarnings(), function ($w) {
            return strpos($w, 'Deprecated:') !== 0;
        }));
        $this->assertCount(count($expectedWarnings), $warnings, implode("\n", $warnings));
        foreach ($expectedWarnings as $i => $expected) {
            $this->assertStringContainsString($expected, $warnings[$i]);
        }
    }

    public function configurationFileNameProvider(): array
    {
        $v3 = "<?php return ['jobs' => ['phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']]]];";
        $local = "<?php return ['flows' => ['options' => ['processes' => 3]]];";

        return [
            '1 alfil.php' => [['alfil.php' => $v3], '', 'alfil.php', false, [], null],
            '2 only qa/alfil.php' => [['qa/alfil.php' => $v3], '', 'qa/alfil.php', false, [], null],
            '3 only githooks.php: deprecated fallback' => [
                ['githooks.php' => $v3], '', 'githooks.php', true, [], null,
            ],
            '4 only qa/githooks.php' => [['qa/githooks.php' => $v3], '', 'qa/githooks.php', true, [], null],
            '5 both in the root: the new name wins' => [
                ['alfil.php' => $v3, 'githooks.php' => $v3], '', 'alfil.php', false,
                ["'githooks.php' is ignored: 'alfil.php' takes precedence."], null,
            ],
            '6 the new name wins over the location' => [
                ['qa/alfil.php' => $v3, 'githooks.php' => $v3], '', 'qa/alfil.php', false,
                ["'githooks.php' is ignored: 'qa/alfil.php' takes precedence."], null,
            ],
            '7 alfil.php + alfil.local.php: merged' => [
                ['alfil.php' => $v3, 'alfil.local.php' => $local], '', 'alfil.php', false, [], 'alfil.local.php',
            ],
            '8 alfil.php + orphan githooks.local.php' => [
                ['alfil.php' => $v3, 'githooks.local.php' => $local], '', 'alfil.php', false,
                ["'githooks.local.php' is ignored next to 'alfil.php': rename it to 'alfil.local.php'."], null,
            ],
            '8b githooks.php + orphan alfil.local.php' => [
                ['githooks.php' => $v3, 'alfil.local.php' => $local], '', 'githooks.php', true,
                ["'alfil.local.php' is ignored next to 'githooks.php': rename it to 'githooks.local.php'."], null,
            ],
            '9 githooks.php + githooks.local.php: merged, deprecated' => [
                ['githooks.php' => $v3, 'githooks.local.php' => $local], '', 'githooks.php', true, [],
                'githooks.local.php',
            ],
            '12 explicit --config=githooks.php: no deprecation' => [
                ['githooks.php' => $v3], 'githooks.php', 'githooks.php', false, [], null,
            ],
            '12b explicit --config wins over a default-named file' => [
                ['alfil.php' => $v3, 'custom.php' => $v3], 'custom.php', 'custom.php', false, [], null,
            ],

            // 4.1: .alfil/alfil.php comes first. Whatever it leaves unread is named.
            '20 only .alfil/alfil.php' => [['.alfil/alfil.php' => $v3], '', '.alfil/alfil.php', false, [], null],
            '21 .alfil/ wins over the root' => [
                ['.alfil/alfil.php' => $v3, 'alfil.php' => $v3], '', '.alfil/alfil.php', false,
                ["'alfil.php' is ignored: '.alfil/alfil.php' takes precedence. Remove it or merge it into '.alfil/alfil.php'."], null,
            ],
            '22 .alfil/ wins over qa/' => [
                ['.alfil/alfil.php' => $v3, 'qa/alfil.php' => $v3], '', '.alfil/alfil.php', false,
                ["'qa/alfil.php' is ignored: '.alfil/alfil.php' takes precedence."], null,
            ],
            '23 .alfil/ wins over the legacy name, without its deprecation' => [
                ['.alfil/alfil.php' => $v3, 'qa/githooks.php' => $v3], '', '.alfil/alfil.php', false,
                ["'qa/githooks.php' is ignored: '.alfil/alfil.php' takes precedence."], null,
            ],
            '24 .alfil/ wins over every other location, each one named in lookup order' => [
                ['.alfil/alfil.php' => $v3, 'qa/githooks.php' => $v3, 'githooks.php' => $v3, 'qa/alfil.php' => $v3, 'alfil.php' => $v3],
                '', '.alfil/alfil.php', false,
                [
                    "'alfil.php' is ignored: '.alfil/alfil.php'",
                    "'qa/alfil.php' is ignored: '.alfil/alfil.php'",
                    "'githooks.php' is ignored: '.alfil/alfil.php'",
                    "'qa/githooks.php' is ignored: '.alfil/alfil.php'",
                ],
                null,
            ],
            '25 .alfil/alfil.php + .alfil/alfil.local.php: merged' => [
                ['.alfil/alfil.php' => $v3, '.alfil/alfil.local.php' => $local], '', '.alfil/alfil.php', false, [],
                '.alfil/alfil.local.php',
            ],
            '26 the override left behind in the root' => [
                ['.alfil/alfil.php' => $v3, 'alfil.local.php' => $local], '', '.alfil/alfil.php', false,
                ["'alfil.local.php' is ignored: '.alfil/alfil.php' takes precedence. Move it to '.alfil/alfil.local.php'."], null,
            ],
            '27 the override left behind in qa/, under its legacy name' => [
                ['.alfil/alfil.php' => $v3, 'qa/githooks.local.php' => $local], '', '.alfil/alfil.php', false,
                ["'qa/githooks.local.php' is ignored: '.alfil/alfil.php' takes precedence. Move it to '.alfil/alfil.local.php'."], null,
            ],
            '28 an override in .alfil/ and another left behind: one merged, the other named' => [
                ['.alfil/alfil.php' => $v3, '.alfil/alfil.local.php' => $local, 'alfil.local.php' => $local], '',
                '.alfil/alfil.php', false,
                ["'alfil.local.php' is ignored: '.alfil/alfil.php' takes precedence."], '.alfil/alfil.local.php',
            ],
            '29 .alfil is a regular file: not a location' => [
                ['.alfil' => 'not a directory', 'alfil.php' => $v3], '', 'alfil.php', false, [], null,
            ],
            '30 .alfil/alfil.php is a directory: not a configuration file' => [
                ['.alfil/alfil.php/' => '', 'qa/alfil.php' => $v3], '', 'qa/alfil.php', false, [], null,
            ],
            '31 an empty .alfil/ changes nothing: the root and qa/ as before, no notice' => [
                ['.alfil/' => '', 'alfil.php' => $v3, 'qa/alfil.php' => $v3], '', 'alfil.php', false, [], null,
            ],
            '32 an override in .alfil/ does not pair with the file of the root' => [
                ['.alfil/alfil.local.php' => $local, 'alfil.php' => $v3], '', 'alfil.php', false, [], null,
            ],
            '33 explicit --config=.alfil/alfil.php: the choice of the user, nothing reported' => [
                ['.alfil/alfil.php' => $v3, 'alfil.php' => $v3, 'alfil.local.php' => $local], '.alfil/alfil.php',
                '.alfil/alfil.php', false, [], null,
            ],
            '34 explicit --config of the root while .alfil/alfil.php exists' => [
                ['.alfil/alfil.php' => $v3, 'alfil.php' => $v3], 'alfil.php', 'alfil.php', false, [], null,
            ],
        ];
    }

    /** @test A .yml that is the only configuration gets the migration message, not "not found". */
    public function it_names_a_leftover_yml_when_it_is_the_only_configuration(): void
    {
        file_put_contents($this->fixturesPath . '/githooks.yml', "Tools:\n  - phpstan\n");

        $this->expectException(UnsupportedConfigurationFormatException::class);
        $this->expectExceptionMessage(
            "YAML configuration files are not supported since 4.0: {$this->fixturesPath}/githooks.yml."
        );

        (new ConfigurationParser($this->fixturesPath))->parse();
    }

    /**
     * A job the parser refuses to build used to vanish without trace: it was
     * absent from getJobs() and only present as a free-text error string, so
     * `conf:check` could not list it among the jobs it reports on and the
     * documented `status: "error"` was unreachable. A non-array declaration was
     * worse still — dropped during inheritance resolution with no error at all.
     *
     * @test
     */
    public function it_records_the_jobs_it_rejects_with_their_errors()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => ['qa' => ['jobs' => ['good', 'bad_type', 'not_an_array']]],
    'jobs' => [
        'good'         => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
        'bad_type'     => ['type' => 'inventado', 'paths' => ['src']],
        'not_an_array' => 'nope',
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $result = (new ConfigurationParser($this->fixturesPath))->parse();
        $rejected = $result->getValidation()->getRejectedJobs();

        $rejectedNames = array_keys($rejected);
        sort($rejectedNames);

        $this->assertSame(['good'], array_keys($result->getJobs()));
        $this->assertSame(['bad_type', 'not_an_array'], $rejectedNames);
        $this->assertStringContainsString("type 'inventado' is not a supported tool", $rejected['bad_type'][0]);
        $this->assertStringContainsString('must be an array', $rejected['not_an_array'][0]);
    }

    /**
     * @test A non-array job is an error on its own: with no other error around
     *       it, the config must still not be reported as valid.
     */
    public function a_non_array_job_alone_makes_the_config_invalid()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => ['qa' => ['jobs' => ['good']]],
    'jobs' => [
        'good'         => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
        'not_an_array' => 'nope',
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $result = (new ConfigurationParser($this->fixturesPath))->parse();

        $this->assertSame(["Job 'not_an_array' must be an array."], $result->getValidation()->getErrors());
    }

    /** @test A config whose jobs all parse records no rejections */
    public function it_records_no_rejected_jobs_for_a_valid_config()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => ['qa' => ['jobs' => ['good']]],
    'jobs' => ['good' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12']],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $result = (new ConfigurationParser($this->fixturesPath))->parse();

        $this->assertSame([], $result->getValidation()->getRejectedJobs());
    }

    /** @test */
    public function it_parses_a_complete_v3_config()
    {
        $config = <<<'PHP'
<?php
return [
    'hooks' => [
        'pre-commit' => ['lint'],
    ],
    'flows' => [
        'options' => ['fail-fast' => false, 'processes' => 2],
        'lint' => [
            'options' => ['fail-fast' => true],
            'jobs'    => ['phpcs_src', 'phpmd_src'],
        ],
    ],
    'jobs' => [
        'phpcs_src' => [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'standard' => 'PSR12',
        ],
        'phpmd_src' => [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode',
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertCount(2, $result->getJobs());
        $this->assertCount(1, $result->getFlows());
        $this->assertNotNull($result->getHooks());
        $refs = $result->getHooks()->resolve('pre-commit');
        $this->assertEquals('lint', $refs[0]->getTarget());
        $this->assertEquals(2, $result->getGlobalOptions()->getProcesses());

        $lintFlow = $result->getFlow('lint');
        $this->assertNotNull($lintFlow);
        $this->assertTrue($lintFlow->getOptions()->isFailFast());
        $this->assertEquals(['phpcs_src', 'phpmd_src'], $lintFlow->getJobs());
    }

    /**
     * @test
     * @dataProvider theDistributedTemplate
     *
     * `conf:init` copies the file as it is, and its examples are there to be
     * uncommented.
     *
     * @param string[] $jobs
     */
    public function it_reads_the_distributed_template_without_a_complaint(string $template, array $jobs)
    {
        file_put_contents($this->fixturesPath . '/alfil.php', $template);

        $result = (new ConfigurationParser($this->fixturesPath))->parse();

        $this->assertSame([], $result->getValidation()->getErrors());
        $this->assertSame([], $result->getValidation()->getWarnings());
        $this->assertSame($jobs, array_keys($result->getJobs()));
    }

    /** @return array<string, array{string, string[]}> */
    public function theDistributedTemplate(): array
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/qa/alfil.dist.php');

        return [
            'as it is' => [$template, ['phpcs-src']],
            // A commented line of code starts with a key or closes an array; the rest is prose.
            'with every example uncommented' => [
                (string) preg_replace('~^(?: *// *)+(?=[\'\]])~m', '', $template),
                [
                    'phpcs-src', 'phpcbf-src', 'phpstan-src', 'phpmd-src', 'parallel-lint', 'phpcpd-all',
                    'phpunit-all', 'psalm-src', 'composer-audit', 'eslint',
                ],
            ],
        ];
    }

    /** @test */
    public function it_reports_errors_for_invalid_v3_config()
    {
        $config = <<<'PHP'
<?php
return [
    'hooks' => [
        'not-a-hook' => ['lint'],
    ],
    'flows' => [
        'lint' => ['jobs' => ['missing_job']],
    ],
    'jobs' => [],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $errors = $result->getValidation()->getErrors();
        $this->assertGreaterThanOrEqual(2, count($errors));
    }

    /** @test */
    public function it_parses_config_without_hooks_section()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'lint' => ['jobs' => ['phpcs_src']],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertNull($result->getHooks());
        $this->assertCount(1, $result->getFlows());
    }

    /** @test */
    public function it_supports_custom_job_type()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'ci' => ['jobs' => ['lint_js']],
    ],
    'jobs' => [
        'lint_js' => [
            'type'   => 'custom',
            'script' => 'npm run lint',
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $job = $result->getJob('lint_js');
        $this->assertNotNull($job);
        $this->assertEquals('custom', $job->getType());
        $this->assertEquals('npm run lint', $job->getConfig()['script']);
    }

    /** @test */
    public function it_reports_type_error_without_confusing_undefined_warning()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['bad_job']],
    ],
    'jobs' => [
        'bad_job' => ['type' => 'nonexistent_tool'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        // Should have the type error
        $this->assertTrue($result->hasErrors());
        $typeError = false;
        foreach ($result->getValidation()->getErrors() as $error) {
            if (strpos($error, 'not a supported tool') !== false) {
                $typeError = true;
            }
        }
        $this->assertTrue($typeError, 'Expected error about unsupported tool type');

        // Bug #9 fix: should NOT have warning about "undefined job"
        foreach ($result->getValidation()->getWarnings() as $warning) {
            $this->assertStringNotContainsString(
                'references undefined job',
                $warning,
                'Should not warn about undefined job when the job has a type error'
            );
        }
    }

    /** @test */
    public function it_treats_empty_array_as_v3_with_errors()
    {
        $config = '<?php return [];';
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        // Empty config is v3 with errors (no jobs section), not v2
        $this->assertTrue($result->hasErrors());
    }

    /** @test */
    public function it_throws_friendly_error_for_nonexistent_file()
    {
        $parser = new ConfigurationParser($this->fixturesPath);

        $this->expectException(\Wtyd\Alfil\Configuration\Exception\ConfigurationFileNotFoundException::class);
        $this->expectExceptionMessage('Configuration file not found');
        $parser->parse($this->fixturesPath . '/does_not_exist.php');
    }

    /** @test */
    public function it_merges_local_override_replacing_scalar_string()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['main-branch' => 'master'],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['main-branch' => 'develop'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertEquals('develop', $result->getGlobalOptions()->getMainBranch());
    }

    /** @test */
    public function it_merges_local_override_replacing_scalar_int()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['processes' => 1],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['processes' => 8],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertEquals(8, $result->getGlobalOptions()->getProcesses());
    }

    /** @test */
    public function it_merges_local_override_replacing_scalar_bool()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['fail-fast' => false],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['fail-fast' => true],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertTrue($result->getGlobalOptions()->isFailFast());
    }

    /** @test */
    public function it_merges_local_override_adding_new_option()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['processes' => 2],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['executable-prefix' => 'docker exec -i app'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertEquals('docker exec -i app', $result->getGlobalOptions()->getExecutablePrefix());
        $this->assertEquals(2, $result->getGlobalOptions()->getProcesses());
    }

    /** @test */
    public function it_merges_local_override_replacing_nested_job_property()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src'], 'level' => '5'],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'jobs' => [
        'phpstan_src' => ['level' => '8'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $job = $result->getJob('phpstan_src');
        $this->assertNotNull($job);
        $this->assertEquals('8', $job->getConfig()['level']);
        $this->assertEquals(['src'], $job->getPaths());
    }

    /** @test */
    public function it_merges_local_override_adding_new_job()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src', 'phpcs_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertCount(2, $result->getJobs());
        $this->assertNotNull($result->getJob('phpstan_src'));
        $this->assertNotNull($result->getJob('phpcs_src'));
    }

    /** @test */
    public function it_merges_local_override_indexed_array_replaces_by_index()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src', 'tests']],
    ],
];
PHP;
        $local = <<<'PHP'
<?php
return [
    'jobs' => [
        'phpstan_src' => ['paths' => ['app']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $job = $result->getJob('phpstan_src');
        // array_replace_recursive replaces by index: index 0 → 'app', index 1 → 'tests' (kept)
        $this->assertEquals(['app', 'tests'], $job->getPaths());
    }

    /** @test */
    public function it_works_without_local_override_file()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $this->assertNull($result->getLocalFilePath());
    }

    /** @test */
    public function it_stores_local_file_path_in_result()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        $local = '<?php return [];';

        file_put_contents($this->fixturesPath . '/alfil.php', $main);
        file_put_contents($this->fixturesPath . '/alfil.local.php', $local);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertNotNull($result->getLocalFilePath());
        $this->assertStringContainsString('alfil.local.php', $result->getLocalFilePath());
    }

    /** @test */
    public function it_reports_null_local_path_when_no_local_file()
    {
        $main = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $main);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertNull($result->getLocalFilePath());
    }

    public function inheritedTimeoutProvider(): array
    {
        return [
            // what the child declares => its timeout
            'nothing: the timeout of the parent' => ['', 60],
            'its own: that one'                  => ["'timeout' => 5,", 5],
            'null: no limit'                     => ["'timeout' => null,", null],
        ];
    }

    /**
     * @test
     * @dataProvider inheritedTimeoutProvider
     * A job that extends one with a timeout could change it but not drop it.
     */
    public function a_job_keeps_changes_or_drops_the_timeout_it_extends(string $declared, ?int $timeout)
    {
        $config = <<<PHP
<?php
return [
    'flows' => ['qa' => ['jobs' => ['child']]],
    'jobs'  => [
        'parent' => ['type' => 'custom', 'script' => 'true', 'timeout' => 60],
        'child'  => ['extends' => 'parent', $declared],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $result = (new ConfigurationParser($this->fixturesPath))->parse();
        $child = $result->getJob('child');

        $this->assertSame([], $result->getValidation()->getErrors());
        $this->assertNotNull($child);
        $this->assertSame($timeout, (new \Wtyd\Alfil\Jobs\JobRegistry())->create($child)->getTimeout());
    }

    /** @test */
    public function it_reports_error_when_job_extends_itself()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['self_ref']],
    ],
    'jobs' => [
        'self_ref' => ['extends' => 'self_ref', 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "Job 'self_ref' cannot extend itself.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_detects_a_two_way_circular_extends()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['a']],
    ],
    'jobs' => [
        'a' => ['extends' => 'b', 'type' => 'phpstan'],
        'b' => ['extends' => 'a', 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $circularErrors = array_filter(
            $result->getValidation()->getErrors(),
            fn($e) => strpos($e, "Circular 'extends' detected") !== false
        );
        $this->assertNotEmpty($circularErrors, 'Expected a circular-extends error');
    }

    /** @test */
    public function it_detects_a_three_way_circular_extends()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['a']],
    ],
    'jobs' => [
        'a' => ['extends' => 'b', 'type' => 'phpstan'],
        'b' => ['extends' => 'c', 'type' => 'phpstan'],
        'c' => ['extends' => 'a', 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $circularErrors = array_filter(
            $result->getValidation()->getErrors(),
            fn($e) => strpos($e, "Circular 'extends' detected") !== false
        );
        $this->assertNotEmpty($circularErrors, 'Expected a circular-extends error in the 3-way cycle');
    }

    /** @test */
    public function it_reports_error_when_parent_job_is_not_defined()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['child']],
    ],
    'jobs' => [
        'child' => ['extends' => 'ghost_parent', 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "Job 'child' extends 'ghost_parent' which is not defined.",
            $result->getValidation()->getErrors()
        );
    }

    /**
     * @test
     * A parent declared after its child is resolved early, on the child's
     * behalf, and reached again when its own turn comes. Its error is reported
     * once, not once per visit.
     */
    public function an_error_of_a_parent_resolved_on_behalf_of_its_child_is_reported_once()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['child']],
    ],
    'jobs' => [
        'child'  => ['extends' => 'parent'],
        'parent' => ['extends' => 'ghost_parent', 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $errors = $parser->parse()->getValidation()->getErrors();

        $this->assertSame(
            ["Job 'parent' extends 'ghost_parent' which is not defined."],
            array_values(array_filter($errors, fn($e) => strpos($e, 'ghost_parent') !== false))
        );
    }

    /** @test */
    public function it_reports_error_when_extends_is_not_a_string()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['child']],
    ],
    'jobs' => [
        'child' => ['extends' => 42, 'type' => 'phpstan'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "Job 'child': 'extends' must be a string.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_resolves_a_three_level_inheritance_chain()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_strict_tests']],
    ],
    'jobs' => [
        'phpstan_base'         => ['type' => 'phpstan', 'paths' => ['src']],
        'phpstan_strict'       => ['extends' => 'phpstan_base', 'level' => '8'],
        'phpstan_strict_tests' => ['extends' => 'phpstan_strict', 'paths' => ['tests']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));

        $job = $result->getJob('phpstan_strict_tests');
        $this->assertNotNull($job);
        $this->assertSame('phpstan', $job->getType());
        $this->assertSame(['tests'], $job->getPaths(), 'child paths must override grandparent paths');
        $this->assertSame('8', $job->getConfig()['level'] ?? null, 'level must be inherited from the middle parent');
    }

    /** @test */
    public function it_parses_a_meta_flow_referencing_normal_flows()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'      => ['jobs' => ['phpcs_src']],
        'lint'    => ['jobs' => ['phpmd_src']],
        'ci-pack' => [
            'flows'   => ['qa', 'lint'],
            'options' => ['processes' => 4, 'fail-fast' => true],
        ],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
        'phpmd_src' => ['type' => 'phpmd', 'paths' => ['src'], 'rules' => 'cleancode'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $meta = $result->getFlow('ci-pack');
        $this->assertNotNull($meta);
        $this->assertTrue($meta->isMetaFlow());
        $this->assertEquals(['qa', 'lint'], $meta->getFlowReferences());
        $this->assertNotNull($meta->getOptions());
        $this->assertEquals(4, $meta->getOptions()->getProcesses());
    }

    /** @test */
    public function it_reports_error_when_meta_flow_references_unknown_flow()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'      => ['jobs' => ['phpcs_src']],
        'ci-pack' => ['flows' => ['qa', 'nope']],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "meta-flow 'ci-pack' references unknown flow 'nope'.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_reports_error_when_meta_flow_nests_another_meta_flow()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'        => ['jobs' => ['phpcs_src']],
        'inner'     => ['flows' => ['qa']],
        'outer'     => ['flows' => ['inner']],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "meta-flow 'outer' references 'inner' which is also a meta-flow; "
            . "nesting is not supported in v3.3.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_reports_error_when_a_name_collides_between_jobs_and_flows()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'dup' => ['jobs' => ['dup']],
    ],
    'jobs' => [
        'dup' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "name 'dup' is declared as both job and flow.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_reports_error_when_flow_declares_both_jobs_and_flows()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpcs_src']],
        'mixed' => ['jobs' => ['phpcs_src'], 'flows' => ['qa']],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "Flow 'mixed' declares both 'jobs' and 'flows'; pick one.",
            $result->getValidation()->getErrors()
        );
    }

    /** @test */
    public function it_emits_warning_when_meta_flow_has_no_flows_declared()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpcs_src']],
        'empty' => ['flows' => []],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertContains(
            "meta-flow 'empty' has no flows declared.",
            $result->getValidation()->getWarnings()
        );
    }

    /** @test */
    public function it_emits_warning_when_meta_flow_contains_a_single_flow()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpcs_src']],
        'solo'  => ['flows' => ['qa']],
    ],
    'jobs' => [
        'phpcs_src' => ['type' => 'phpcs', 'paths' => ['src'], 'standard' => 'PSR12'],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
        $singleWarning = array_filter(
            $result->getValidation()->getWarnings(),
            fn($w) => strpos($w, "meta-flow 'solo' contains a single flow") !== false
        );
        $this->assertNotEmpty($singleWarning);
    }

    /** @test */
    public function child_keys_override_parent_keys_when_extending()
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['child']],
    ],
    'jobs' => [
        'parent' => [
            'type'     => 'phpstan',
            'paths'    => ['src'],
            'level'    => '5',
        ],
        'child' => [
            'extends' => 'parent',
            'level'   => '9',
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));

        $child = $result->getJob('child');
        $this->assertNotNull($child);
        $this->assertSame('phpstan', $child->getType(), 'type inherited from parent');
        $this->assertSame(['src'], $child->getPaths(), 'paths inherited from parent');
        $this->assertSame('9', $child->getConfig()['level'] ?? null, 'level overridden by child');
    }

    /**
     * @test
     * @dataProvider jobsThatExtend
     *
     * `extends` is shorthand: the child is the job it would be with every key
     * written in it, and the parent, in the same flow, is still its own job.
     *
     * @param array<string, array<string, mixed>> $jobs
     * @param array<string, mixed> $child the same child, with nothing left to inherit
     * @param string[] $warnings
     */
    public function a_job_that_extends_is_read_as_if_it_were_written_in_full(array $jobs, array $child, array $warnings)
    {
        $extending = $this->parseTheJobs($jobs);
        $inFull = $this->parseTheJobs(array_replace($jobs, ['child' => $child]));

        $this->assertEquals($inFull->getJobs(), $extending->getJobs());
        $this->assertSame([], $extending->getValidation()->getErrors());
        $this->assertSame($warnings, $extending->getValidation()->getWarnings());
    }

    /** @return array<string, array{array<string, array<string, mixed>>, array<string, mixed>, string[]}> */
    public function jobsThatExtend(): array
    {
        $phpcs = ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => ['src', 'app']];
        $custom = ['type' => 'custom', 'script' => 'true'];
        $limits = ['warn-above' => 100, 'fail-above' => 200];

        return [
            'from a parent declared further down' => [
                ['child' => ['extends' => 'parent'], 'parent' => $phpcs],
                $phpcs,
                [],
            ],
            'a shorter list, which replaces the whole list' => [
                ['parent' => $phpcs, 'child' => ['extends' => 'parent', 'paths' => ['tests']]],
                ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => ['tests']],
                [],
            ],
            'half a map, which replaces the whole map' => [
                ['parent' => $custom + ['memory' => $limits], 'child' => ['extends' => 'parent', 'memory' => ['fail-above' => 900]]],
                $custom + ['memory' => ['fail-above' => 900]],
                [],
            ],
            'null, which is not the same as not saying it' => [
                ['parent' => $custom + ['executable-prefix' => 'env'], 'child' => ['extends' => 'parent', 'executable-prefix' => null]],
                $custom + ['executable-prefix' => null],
                [],
            ],
            'another type, with the same keys' => [
                ['parent' => $phpcs, 'child' => ['extends' => 'parent', 'type' => 'phpcbf']],
                ['type' => 'phpcbf', 'standard' => 'PSR12', 'paths' => ['src', 'app']],
                [],
            ],
            'another type, without one of the keys' => [
                ['parent' => $phpcs, 'child' => ['extends' => 'parent', 'type' => 'custom', 'script' => 'true']],
                $custom + ['standard' => 'PSR12', 'paths' => ['src', 'app']],
                ["Job 'child': unknown key 'standard' for type 'custom'."],
            ],
        ];
    }

    /**
     * @test
     * @dataProvider parentsThatAreNotAJob
     *
     * A job that is only there to be extended is still a job, and has to be a
     * valid one: what it lacks is said even if the child has it.
     *
     * @param array<string, mixed> $parent
     */
    public function a_parent_that_is_not_a_valid_job_is_an_error_even_if_the_child_is(array $parent, string $error)
    {
        $result = $this->parseTheJobs([
            'parent' => $parent,
            'child'  => ['extends' => 'parent', 'type' => 'custom', 'script' => 'true'],
        ]);

        $this->assertSame([$error], $result->getValidation()->getErrors());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public function parentsThatAreNotAJob(): array
    {
        return [
            'without a type' => [['paths' => ['src']], "Job 'parent' is missing the required 'type' key."],
            'custom, without a command' => [
                ['type' => 'custom'],
                "Job 'parent': custom jobs require a 'script' or 'executable-path' key.",
            ],
        ];
    }

    /** @param array<string, array<string, mixed>> $jobs all of them in one flow */
    private function parseTheJobs(array $jobs): ConfigurationResult
    {
        (new ConfigurationFileBuilder($this->fixturesPath))
            ->setName('alfil.php')
            ->withoutDefaults()
            ->addV3Flow('qa', array_keys($jobs))
            ->setV3Jobs($jobs)
            ->buildInFileSystem();

        return (new ConfigurationParser($this->fixturesPath))->parse();
    }

    /** @test */
    public function it_reports_error_when_job_memory_exceeds_global_memory_budget(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => [
            'memory-budget' => ['warn-above' => 3000, 'fail-above' => 3500],
        ],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 5000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getValidation()->getErrors());
        $this->assertStringContainsString('phpstan_src', $errorText);
        $this->assertStringContainsString('memory', $errorText);
        $this->assertStringContainsString('5000', $errorText);
        $this->assertStringContainsString('3000', $errorText);
        $this->assertStringContainsString('could never run', $errorText);
    }

    /** @test */
    public function it_reports_error_when_job_memory_exceeds_per_flow_memory_budget(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => [
            'options' => [
                'memory-budget' => ['warn-above' => 1000],
            ],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 2000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getValidation()->getErrors());
        $this->assertStringContainsString('phpstan_src', $errorText);
        $this->assertStringContainsString("flow 'qa'", $errorText);
        $this->assertStringContainsString('could never run', $errorText);
    }

    /** @test */
    public function it_does_not_report_error_when_job_memory_fits_budget(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => [
            'memory-budget' => ['warn-above' => 3000, 'fail-above' => 3500],
        ],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 2000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
    }

    /** @test */
    public function it_does_not_report_error_when_job_has_memory_but_no_budget_declared(): void
    {
        // processes=4 covers phpstan's default 4 workers so the cores cross-flow
        // validator stays silent — the focus of this test is that no
        // memory-related error is emitted when memory-budget is absent.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['processes' => 4],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 2000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors());
        $this->assertEmpty($result->getValidation()->getWarnings());
    }


    /** @test */
    public function it_does_not_report_error_when_job_memory_equals_budget_reference(): void
    {
        // Kills GreaterThan `>` -> `>=` boundary on reserve > ref at line 176
        // (validateReserveAgainstGlobalBudget). Reserve == ref must be
        // accepted; with `>=` the mutant would error at the boundary.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => [
            'memory-budget' => ['warn-above' => 3000, 'fail-above' => 4000],
        ],
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 3000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
    }

    /** @test */
    public function it_does_not_report_error_when_job_memory_equals_per_flow_budget_reference(): void
    {
        // Same boundary, this time on the per-flow validator at line 202.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => [
            'options' => [
                'memory-budget' => ['warn-above' => 2000, 'fail-above' => 3000],
            ],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 2000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertFalse($result->hasErrors(), implode("\n", $result->getValidation()->getErrors()));
    }

    /** @test */
    public function it_only_validates_memory_against_flows_that_contain_the_job(): void
    {
        // Kills Continue_ at line 199 in validateReserveAgainstFlowBudgets:
        // without the early-continue, the function would also validate
        // budget for flows that DO NOT contain the job. Here flow 'qa'
        // has the job (no error: memory 1500 fits 2000); flow 'lint' has
        // a different job and a tiny budget that the job's memory would
        // violate, so a Continue_ removal would surface a spurious error
        // saying the job exceeds 'lint's budget.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => [
            'options' => [
                'memory-budget' => ['warn-above' => 2000],
            ],
            'jobs' => ['phpstan_src'],
        ],
        'lint' => [
            'options' => [
                'memory-budget' => ['warn-above' => 100],
            ],
            'jobs' => ['phpcs_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'memory' => 1500,
        ],
        'phpcs_src' => [
            'type'  => 'phpcs',
            'paths' => ['src'],
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $errorText = implode("\n", $result->getValidation()->getErrors());
        $this->assertFalse($result->hasErrors(), $errorText);
        $this->assertStringNotContainsString("flow 'lint'", $errorText);
    }

    /**
     * @test
     * Mata el mutante Continue_ → Break_ en línea 194: el primer flow no
     * contiene el job, el segundo sí y tiene un budget que el job excede.
     * Real salta el primero y reporta el error del segundo; mutado aborta
     * el foreach y el error nunca se reporta.
     */
    public function validate_continues_after_flow_without_the_job(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'unrelated' => [
            'jobs' => ['phpcs_src'],
        ],
        'qa' => [
            'options' => ['memory-budget' => ['warn-above' => 50]],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'memory' => 100],
        'phpcs_src'   => ['type' => 'phpcs', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $errorText = implode("\n", $result->getValidation()->getErrors());
        $this->assertTrue($result->hasErrors(), 'expected error from flow qa');
        $this->assertStringContainsString("flow 'qa'", $errorText);
    }

    /**
     * @test
     * Mata el mutante Continue_ → Break_ en línea 199: primer flow tiene el
     * job pero sin budget; segundo lo tiene y el budget queda corto. Real
     * salta el primero y reporta el error del segundo; mutado aborta.
     */
    public function validate_continues_after_flow_with_no_memory_budget(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'no_budget' => [
            'jobs' => ['phpstan_src'],
        ],
        'tight' => [
            'options' => ['memory-budget' => ['warn-above' => 50]],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'memory' => 100],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $errorText = implode("\n", $result->getValidation()->getErrors());
        $this->assertTrue($result->hasErrors(), 'expected error from flow tight');
        $this->assertStringContainsString("flow 'tight'", $errorText);
    }

    /**
     * @test
     * Mata el mutante Continue_ → Break_ en línea 354: meta-flow vacío
     * seguido de un meta-flow con referencia desconocida. Real avisa del
     * primero y luego marca como error la referencia inválida del segundo;
     * mutado aborta el foreach tras el primer warning.
     */
    public function meta_flow_validation_continues_after_empty_meta_flow(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpstan_src']],
        'empty' => ['flows' => []],
        'bad'   => ['flows' => ['nonexistent_flow']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode(' ', $result->getValidation()->getWarnings());
        $errorText   = implode(' ', $result->getValidation()->getErrors());
        $this->assertStringContainsString("meta-flow 'empty' has no flows declared", $warningText);
        $this->assertStringContainsString("meta-flow 'bad' references unknown flow 'nonexistent_flow'", $errorText);
    }

    /** @test */
    public function it_reports_error_when_jobs_section_is_empty(): void
    {
        // Kills ReturnRemoval at line 220 (parseJobs early-out): without
        // the return, resolveJobInheritance() would still be called on
        // an empty array and the foreach below would do nothing — but
        // the error message would still be added. The observable
        // difference is subtle: with the return, no jobs map is built;
        // without it, the empty map is still built and returned. Pin
        // the error contract.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa' => ['jobs' => ['phpstan_src']],
    ],
    'jobs' => [],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $this->assertTrue($result->hasErrors());
        $errorText = implode(' ', $result->getValidation()->getErrors());
        $this->assertStringContainsString("'jobs'", $errorText);
        $this->assertStringContainsString('missing or empty', $errorText);
    }

    /** @test */
    public function meta_flow_with_empty_references_emits_warning(): void
    {
        // Pins the "no flows declared" warning text. Note: the
        // Continue_ on line 354 is structurally equivalent (the body
        // after the empty-references branch evaluates to a no-op for
        // empty references too: count===1 is false, foreach iterates
        // zero times). We keep this test for assertion strength on
        // the warning text — the Continue_ mutant is documented as
        // an equivalent escape and does NOT need extra coverage.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpstan_src']],
        'empty' => ['flows' => []],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode(' ', $result->getValidation()->getWarnings());
        $this->assertStringContainsString("meta-flow 'empty' has no flows declared", $warningText);
    }

    /** @test */
    public function single_flow_meta_flow_warning_pins_exact_message(): void
    {
        // Kills Concat / ConcatOperandRemoval on the warning string at
        // line 359 (single-flow meta-flow). Pin the full message
        // structure: the meta-flow name + the "single flow" keyword +
        // the "consider declaring options on the flow itself" tail.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpstan_src']],
        'solo'  => ['flows' => ['qa']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode(' ', $result->getValidation()->getWarnings());
        $this->assertStringContainsString("meta-flow 'solo'", $warningText);
        $this->assertStringContainsString('contains a single flow', $warningText);
        $this->assertStringContainsString('consider declaring options on the flow itself', $warningText);
    }

    /** @test */
    public function meta_flow_with_unknown_reference_continues_to_validate_remaining_references(): void
    {
        // Kills Continue_ at line 367 inside the references foreach:
        // 'pack' references three flows. 'qa' is valid. 'nope' is
        // unknown. 'inner' is also a meta-flow (nesting). Without the
        // continue after the "unknown flow" error, the function would
        // try to access $flows['nope']->isMetaFlow() on the next
        // statement and crash. With the continue, the validator skips
        // 'nope' and proceeds to flag 'inner' as nested.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'qa'    => ['jobs' => ['phpstan_src']],
        'inner' => ['flows' => ['qa']],
        'pack'  => ['flows' => ['qa', 'nope', 'inner']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'paths' => ['src']],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $errorText = implode("\n", $result->getValidation()->getErrors());
        $this->assertStringContainsString("'pack' references unknown flow 'nope'", $errorText);
        $this->assertStringContainsString("references 'inner' which is also a meta-flow", $errorText);
    }

    // cores cross-validation against flow.processes (v3.3 — uncontrollable jobs)
    // The flow rules. Both phpstan (workers from .neon, no CLI flag) and
    // custom (opaque scripts) are uncontrollable: GitHooks cannot force the
    // tool to honour the budget. Cross-flow validation surfaces the
    // mismatch as a warning so the user knows other jobs in the flow will
    // wait in serial — without forcing them to fix it (it is a valid
    // trade-off when the dev knows their machine can absorb it).

    /** @test */
    public function it_warns_when_custom_cores_exceeds_per_flow_processes(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'local' => [
            'options' => ['processes' => 4],
            'jobs' => ['eslint'],
        ],
    ],
    'jobs' => [
        'eslint' => [
            'type'   => 'custom',
            'script' => 'npx eslint src/',
            'cores'  => 8,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("'eslint'", $warningText);
        $this->assertStringContainsString("flow 'local'", $warningText);
        $this->assertStringContainsString('cores', $warningText);
        $this->assertStringContainsString('8', $warningText);
        $this->assertStringContainsString('4', $warningText);
        $this->assertStringContainsString('saturate', $warningText);
        // It is a warning, not an error: the user may know what they're doing.
        $this->assertFalse(
            $result->hasErrors(),
            'cores > processes for an uncontrollable job is a warning, not an error: '
            . implode("\n", $result->getValidation()->getErrors())
        );
    }

    /** @test */
    public function it_warns_when_custom_cores_exceeds_global_processes(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'options' => ['processes' => 2],
        'qa' => ['jobs' => ['eslint']],
    ],
    'jobs' => [
        'eslint' => [
            'type'   => 'custom',
            'script' => 'npx eslint src/',
            'cores'  => 8,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("'eslint'", $warningText);
        $this->assertStringContainsString("flow 'qa'", $warningText);
        $this->assertStringContainsString('saturate', $warningText);
    }

    /** @test */
    public function it_does_not_warn_when_custom_cores_fits_flow_processes(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'ci' => [
            'options' => ['processes' => 16],
            'jobs' => ['eslint'],
        ],
    ],
    'jobs' => [
        'eslint' => [
            'type'   => 'custom',
            'script' => 'npx eslint src/',
            'cores'  => 8,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringNotContainsString('saturate', $warningText);
    }

    /** @test */
    public function it_warns_only_in_flows_where_custom_cores_exceeds_processes(): void
    {
        // Same job in two flows: 'local' (processes=4 → exceeds), 'ci'
        // (processes=16 → fits). The job declaration is the maximum
        // capacity; each flow caps it. Warning only fires for the flow
        // that cannot accommodate it.
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'local' => [
            'options' => ['processes' => 4],
            'jobs' => ['eslint'],
        ],
        'ci' => [
            'options' => ['processes' => 16],
            'jobs' => ['eslint'],
        ],
    ],
    'jobs' => [
        'eslint' => [
            'type'   => 'custom',
            'script' => 'npx eslint src/',
            'cores'  => 8,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("flow 'local'", $warningText);
        $this->assertStringNotContainsString("flow 'ci'", $warningText);
    }

    /** @test */
    public function it_warns_when_phpstan_neon_workers_exceed_flow_processes(): void
    {
        $neonPath = $this->fixturesPath . '/phpstan-test.neon';
        file_put_contents($neonPath, "parameters:\n    maximumNumberOfProcesses: 8\n");

        $config = <<<PHP
<?php
return [
    'flows' => [
        'local' => [
            'options' => ['processes' => 2],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'config' => '$neonPath',
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("'phpstan_src'", $warningText);
        $this->assertStringContainsString("flow 'local'", $warningText);
        $this->assertStringContainsString('8', $warningText);
        $this->assertStringContainsString('2', $warningText);
        $this->assertStringContainsString('saturate', $warningText);
        // Warning, not error.
        $this->assertFalse(
            $result->hasErrors(),
            implode("\n", $result->getValidation()->getErrors())
        );

        @unlink($neonPath);
    }

    /** @test */
    public function it_does_not_warn_when_phpstan_neon_workers_fit_flow_processes(): void
    {
        $neonPath = $this->fixturesPath . '/phpstan-test.neon';
        file_put_contents($neonPath, "parameters:\n    maximumNumberOfProcesses: 4\n");

        $config = <<<PHP
<?php
return [
    'flows' => [
        'ci' => [
            'options' => ['processes' => 8],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'config' => '$neonPath',
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringNotContainsString('saturate', $warningText);

        @unlink($neonPath);
    }

    /**
     * @test
     *
     */
    public function memory_exceeds_budget_message_is_assembled_with_exact_text(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'ci' => [
            'options' => ['memory-budget' => ['warn-above' => 1000]],
            'jobs' => ['phpstan_src'],
        ],
    ],
    'jobs' => [
        'phpstan_src' => [
            'type'   => 'phpstan',
            'paths'  => ['src'],
            'memory' => 2000,
        ],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $expected = "Job 'phpstan_src': 'memory' (2000) exceeds memory-budget (1000) "
            . "declared in flow 'ci' — could never run.";
        $this->assertContains($expected, $result->getValidation()->getErrors());
    }

    /**
     * @test
     *
     * Two flows, in declaration order: the first does NOT contain the
     * uncontrollable job, the second DOES and triggers a warning. With
     * `continue`, both are scanned and the second emits the warning. With
     * `break`, the loop terminates on the first iteration and the second
     * flow is never validated.
     */
    public function cores_against_flows_continues_past_flows_that_do_not_contain_the_job(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'other_flow' => [
            'options' => ['processes' => 1],
            'jobs' => ['some_other'],
        ],
        'ci' => [
            'options' => ['processes' => 2],
            'jobs' => ['custom_heavy'],
        ],
    ],
    'jobs' => [
        'some_other'   => ['type' => 'custom', 'script' => 'true'],
        'custom_heavy' => ['type' => 'custom', 'script' => 'true', 'cores' => 8],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("flow 'ci'", $warningText);
        $this->assertStringContainsString("'custom_heavy'", $warningText);
        $this->assertStringContainsString('saturate', $warningText);
    }

    /**
     * @test
     *
     *     declared cores fit the flow's processes.
     *
     * Two flows, in declaration order: the first FITS (continue), the
     * second EXCEEDS (warning). With `break`, the second is never reached
     * because the first short-circuits the loop on the "fits" branch.
     */
    public function cores_against_flows_continues_past_flows_where_job_fits(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'fits_flow' => [
            'options' => ['processes' => 16],
            'jobs' => ['custom_heavy'],
        ],
        'exceeds_flow' => [
            'options' => ['processes' => 2],
            'jobs' => ['custom_heavy'],
        ],
    ],
    'jobs' => [
        'custom_heavy' => ['type' => 'custom', 'script' => 'true', 'cores' => 8],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $warningText = implode("\n", $result->getValidation()->getWarnings());
        $this->assertStringContainsString("flow 'exceeds_flow'", $warningText);
        $this->assertStringNotContainsString("flow 'fits_flow'", $warningText);
    }

    /**
     * @test
     *
     * Pin the FOUR-fragment concatenation verbatim — only an exact-string
     * match catches the multiple Concat / ConcatOperandRemoval variants
     * that the report flagged on L304.
     */
    public function cores_exceeds_processes_warning_message_is_assembled_with_exact_text(): void
    {
        $config = <<<'PHP'
<?php
return [
    'flows' => [
        'ci' => [
            'options' => ['processes' => 2],
            'jobs' => ['custom_heavy'],
        ],
    ],
    'jobs' => [
        'custom_heavy' => ['type' => 'custom', 'script' => 'true', 'cores' => 8],
    ],
];
PHP;
        file_put_contents($this->fixturesPath . '/alfil.php', $config);

        $parser = new ConfigurationParser($this->fixturesPath);
        $result = $parser->parse();

        $expected = "Job 'custom_heavy' in flow 'ci': cores=8 exceeds the flow's "
            . "processes (2). The job will saturate the budget while "
            . "running; other jobs in the flow will wait in serial. Adjust "
            . "either side or accept this trade-off.";

        $this->assertContains($expected, $result->getValidation()->getWarnings());
    }
}
