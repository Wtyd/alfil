<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs\CacheResolver;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Jobs\CacheResolver\PhpstanCacheResolver;

/**
 * Covers the resolver behind PhpstanJob::getCachePaths.
 * Factor table:
 *   - file presence: missing / a directory / present
 *   - tmpDir: absent / literal / placeholder %currentWorkingDirectory% / placeholder %rootDir%
 *   - includes: 0 / 1 / N / nested / cyclic / override-by-child / override-by-last-include
 *   - placement: in-line comment / commented-out
 */
class PhpstanCacheResolverTest extends UnitTestCase
{
    /** @var string[] */
    private array $paths = [];

    private string $sandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/phpstan-resolver-' . uniqid('', true);
        mkdir($this->sandbox, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $p) {
            if (is_file($p)) {
                @unlink($p);
            }
        }
        if (is_dir($this->sandbox)) {
            $this->removeDir($this->sandbox);
        }
        parent::tearDown();
    }

    /** @test */
    public function returns_null_when_config_file_does_not_exist()
    {
        $this->assertNull(PhpstanCacheResolver::resolve($this->sandbox . '/missing.neon'));
    }

    /** @test A directory can be read, but it is not a file to read a tmpDir from. */
    public function returns_null_when_the_config_path_is_a_directory()
    {
        $this->assertNull(PhpstanCacheResolver::resolve($this->sandbox));
    }

    /** @test */
    public function returns_null_when_neon_has_no_tmpdir_and_no_includes()
    {
        $path = $this->writeNeon('basic.neon', "parameters:\n    level: 8\n");

        $this->assertNull(PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function returns_the_tmpdir_declared_directly()
    {
        $path = $this->writeNeon('literal.neon', "parameters:\n    tmpDir: var/cache/phpstan\n");

        $this->assertSamePath($this->inSandbox('var/cache/phpstan'), PhpstanCacheResolver::resolve($path));
    }

    /**
     * PHPStan takes a relative tmpDir from the directory of the .neon that
     * declares it, whatever the working directory. Factor table:
     *   - form of the value: relative (`cache`, `./cache`, `../var/cache`) / absolute (POSIX,
     *     Windows) / with a placeholder that is not expanded
     *   - declared in: the config of the job, in a subdirectory / a file it includes from
     *     another directory / both
     * Pathogenic class: relative × a .neon that is not in the working directory (`qa/phpstan.neon`).
     *
     * `{sandbox}` is the directory the files are written in.
     */
    public function tmpDirFormProvider(): array
    {
        $config = function (string $tmpDir, string $includes = ''): string {
            return $includes . "parameters:\n    tmpDir: $tmpDir\n";
        };
        $including = "includes:\n    - ../conf/base.neon\n";

        return [
            'relative'                                           => [
                ['qa/phpstan.neon' => $config('cache')], '{sandbox}/qa/cache',
            ],
            'relative with ./'                                   => [
                ['qa/phpstan.neon' => $config('./cache')], '{sandbox}/qa/./cache',
            ],
            'relative with ../'                                  => [
                ['qa/phpstan.neon' => $config('../var/cache')], '{sandbox}/qa/../var/cache',
            ],
            'relative, with what a Windows drive looks like further in' => [
                ['qa/phpstan.neon' => $config("'my-c:/x'")], '{sandbox}/qa/my-c:/x',
            ],
            'relative, in a file included from another directory' => [
                ['conf/base.neon' => $config('cache'), 'qa/phpstan.neon' => $including], '{sandbox}/conf/cache',
            ],
            'relative in both: the config of the job wins, from its own directory' => [
                ['conf/base.neon' => $config('cache'), 'qa/phpstan.neon' => $config('own', $including)], '{sandbox}/qa/own',
            ],
            'absolute'                                           => [
                ['qa/phpstan.neon' => $config('/var/cache/phpstan')], '/var/cache/phpstan',
            ],
            'absolute on Windows, with backslashes'              => [
                ['qa/phpstan.neon' => $config('C:\\cache\\phpstan')], 'C:\\cache\\phpstan',
            ],
            'absolute on Windows, with slashes'                  => [
                ['qa/phpstan.neon' => $config('c:/cache/phpstan')], 'c:/cache/phpstan',
            ],
            'with a placeholder that is not expanded'            => [
                ['qa/phpstan.neon' => $config('var/%env.CACHE%')], 'var/%env.CACHE%',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider tmpDirFormProvider
     *
     * @param array<string, string> $files
     */
    public function a_relative_tmpdir_is_taken_from_the_directory_of_the_neon_that_declares_it(array $files, string $expected)
    {
        foreach ($files as $name => $content) {
            @mkdir(dirname("$this->sandbox/$name"), 0755, true);
            file_put_contents("$this->sandbox/$name", $content);
        }

        $this->assertSamePath(
            str_replace('{sandbox}', (string) realpath($this->sandbox), $expected),
            PhpstanCacheResolver::resolve("$this->sandbox/qa/phpstan.neon")
        );
    }

    /** @test */
    public function expands_current_working_directory_placeholder()
    {
        $path = $this->writeNeon('cwd.neon', "parameters:\n    tmpDir: %currentWorkingDirectory%/qa/luz/cache\n");

        $expected = (getcwd() ?: '.') . '/qa/luz/cache';
        $this->assertSame($expected, PhpstanCacheResolver::resolve($path));
    }

    /**
     * `%rootDir%` is PHPStan's own: the directory it is installed in, not the
     * one of the .neon. Factor table:
     *   - PHPStan in `vendor/` of the working directory: yes / no
     *   - how it is used: a path inside the package / the classic way back to the project
     */
    public function rootDirProvider(): array
    {
        return [
            'installed, a path inside the package'                => [
                true, '%rootDir%/cache', '{project}/vendor/phpstan/phpstan/cache',
            ],
            'installed, the way back to the project'              => [
                true, '%rootDir%/../../../var/cache', '{project}/vendor/phpstan/phpstan/../../../var/cache',
            ],
            'not installed: left as it is, for the caller to say' => [false, '%rootDir%/cache', '%rootDir%/cache'],
        ];
    }

    /**
     * @test
     * @dataProvider rootDirProvider
     */
    public function root_dir_is_where_phpstan_is_installed(bool $installed, string $tmpDir, string $expected)
    {
        $project = realpath($this->sandbox) . '/project';
        mkdir("$project/qa", 0755, true);
        if ($installed) {
            mkdir("$project/vendor/phpstan/phpstan", 0755, true);
        }
        file_put_contents("$project/qa/phpstan.neon", "parameters:\n    tmpDir: $tmpDir\n");
        $cwd = (string) getcwd();
        chdir($project);
        try {
            $resolved = PhpstanCacheResolver::resolve('qa/phpstan.neon');
        } finally {
            chdir($cwd);
        }

        $this->assertSamePath(str_replace('{project}', $project, $expected), $resolved);
    }

    /** @test */
    public function resolves_tmpdir_from_single_include()
    {
        $this->writeNeon('base.neon', "parameters:\n    tmpDir: %currentWorkingDirectory%/qa/luz/cache\n");
        $child = $this->writeNeon('child.neon', "includes:\n    - base.neon\nparameters:\n    level: 8\n");

        $expected = (getcwd() ?: '.') . '/qa/luz/cache';
        $this->assertSame($expected, PhpstanCacheResolver::resolve($child));
    }

    /** @test */
    public function child_tmpdir_overrides_included_base()
    {
        $this->writeNeon('base.neon', "parameters:\n    tmpDir: base/cache\n");
        $child = $this->writeNeon('child.neon', "includes:\n    - base.neon\nparameters:\n    tmpDir: child/cache\n");

        $this->assertSamePath($this->inSandbox('child/cache'), PhpstanCacheResolver::resolve($child));
    }

    /** @test */
    public function last_sibling_include_with_tmpdir_wins()
    {
        $this->writeNeon('first.neon', "parameters:\n    tmpDir: first/cache\n");
        $this->writeNeon('second.neon', "parameters:\n    tmpDir: second/cache\n");
        $entry = $this->writeNeon('entry.neon', "includes:\n    - first.neon\n    - second.neon\n");

        $this->assertSamePath($this->inSandbox('second/cache'), PhpstanCacheResolver::resolve($entry));
    }

    /** @test */
    public function recurses_through_nested_includes_three_levels_deep()
    {
        $this->writeNeon('deep.neon', "parameters:\n    tmpDir: deep/cache\n");
        $this->writeNeon('mid.neon', "includes:\n    - deep.neon\n");
        $entry = $this->writeNeon('top.neon', "includes:\n    - mid.neon\n");

        $this->assertSamePath($this->inSandbox('deep/cache'), PhpstanCacheResolver::resolve($entry));
    }

    /** @test */
    public function cyclic_includes_do_not_loop_and_still_resolve_tmpdir()
    {
        $a = $this->writeNeon('a.neon', "includes:\n    - b.neon\nparameters:\n    tmpDir: a/cache\n");
        $this->writeNeon('b.neon', "includes:\n    - a.neon\n");

        $this->assertSamePath($this->inSandbox('a/cache'), PhpstanCacheResolver::resolve($a));
    }

    /** @test */
    public function commented_tmpdir_line_is_ignored()
    {
        $path = $this->writeNeon('commented.neon', "parameters:\n    # tmpDir: ignored/cache\n    level: 8\n");

        $this->assertNull(PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function inline_comment_after_tmpdir_is_stripped()
    {
        $path = $this->writeNeon('inline.neon', "parameters:\n    tmpDir: real/cache  # inline comment\n");

        $this->assertSamePath($this->inSandbox('real/cache'), PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function tmpdir_inside_services_block_is_not_picked_up()
    {
        // Adversarial: a service constructor argument named tmpDir would be a
        // false positive without context tracking. NEON tmpDir for PHPStan
        // lives only under top-level "parameters:".
        $path = $this->writeNeon('services.neon', "services:\n    -\n        class: My\\Service\n        arguments:\n            tmpDir: '/wrong'\nparameters:\n    level: 8\n");

        $this->assertNull(PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function tmpdir_is_only_picked_when_under_top_level_parameters()
    {
        // Same factor: tmpDir under nested or non-parameters key is ignored.
        $path = $this->writeNeon(
            'nested.neon',
            "phpstan:\n    parameters:\n        tmpDir: nested\nparameters:\n    tmpDir: real\n"
        );

        $this->assertSamePath($this->inSandbox('real'), PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function multiple_tmpdir_in_same_file_picks_the_last_one()
    {
        $path = $this->writeNeon(
            'multi.neon',
            "parameters:\n    tmpDir: first\nparameters:\n    tmpDir: second\n"
        );

        $this->assertSamePath($this->inSandbox('second'), PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function commented_include_line_is_ignored()
    {
        $this->writeNeon('base.neon', "parameters:\n    tmpDir: from_base\n");
        $this->writeNeon('other.neon', "parameters:\n    tmpDir: from_other\n");
        $entry = $this->writeNeon('entry.neon', "includes:\n#    - base.neon\n    - other.neon\n");

        $this->assertSamePath($this->inSandbox('from_other'), PhpstanCacheResolver::resolve($entry));
    }

    /** @test */
    public function include_path_with_dot_dot_resolves_correctly()
    {
        mkdir($this->sandbox . '/sub', 0755, true);
        $this->writeNeon('base.neon', "parameters:\n    tmpDir: from_base\n");
        $childPath = $this->sandbox . '/sub/child.neon';
        file_put_contents($childPath, "includes:\n    - ../base.neon\n");
        $this->paths[] = $childPath;

        $this->assertSamePath($this->inSandbox('from_base'), PhpstanCacheResolver::resolve($childPath));

        @rmdir($this->sandbox . '/sub');
    }

    /** @test */
    public function tmpdir_with_quoted_path_strips_quotes_only()
    {
        $path = $this->writeNeon('quoted.neon', "parameters:\n    tmpDir: '/path with spaces/cache'\n");

        $this->assertSame('/path with spaces/cache', PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function unknown_placeholder_is_left_literal_for_caller_to_decide()
    {
        // The resolver intentionally leaves unrecognised placeholders alone.
        // PhpstanJob detects '%' in the result and emits the warning instead.
        $path = $this->writeNeon('env.neon', "parameters:\n    tmpDir: %env.HOME%/cache\n");

        $this->assertSame('%env.HOME%/cache', PhpstanCacheResolver::resolve($path));
    }

    /** @test */
    public function absolute_include_path_is_used_verbatim()
    {
        $base = $this->writeNeon('abs-base.neon', "parameters:\n    tmpDir: abs/cache\n");
        $child = $this->writeNeon('abs-child.neon', "includes:\n    - $base\n");

        $this->assertSamePath($this->inSandbox('abs/cache'), PhpstanCacheResolver::resolve($child));
    }

    /**
     *       L2164 / L2177 (anchors on `/^parameters:\s*$/`),
     *       L2034 (`$inIncludes = false` initial), L2138 (`$insideParameters = false` initial),
     *       L2086 (anchor `^` on the entry regex `^\s+-\s+…`),
     *       L2125 (`$inIncludes = false` on exit-includes branch),
     *       L2202 / L2215 (IncrementInteger on `$line[0]` in isTopLevelKey).
     *
     * Each row exercises a single anchor / initial-flag invariant.
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    public function neonAnchorAndFlagProvider(): array
    {
        return [
            // L2047 `^includes:` — caret anchors at line start; a leading `#` must not match.
            'commented-out includes is ignored' => [
                "# includes:\n    - missing.neon\nparameters:\n    tmpDir: /tmp/anchor-caret\n",
                '/tmp/anchor-caret',
            ],
            // L2060 `includes:\s*$` — dollar anchors at line end; trailing content disables the marker.
            'includes with trailing content is not a section marker' => [
                "includes: not-a-section\nparameters:\n    tmpDir: /tmp/anchor-dollar\n",
                '/tmp/anchor-dollar',
            ],
            // L2164 / L2177 `^parameters:\s*$` — same logic for the tmpDir section.
            'parameters with trailing content is not a section marker' => [
                "parameters: not-a-section\nignored: 1\n",
                null,
            ],
            // L2086 `^\s+-\s+` — caret on the entry regex; an entry line without indentation is ignored.
            'entry without leading indentation is not an include' => [
                "includes:\n- looks-like-entry\nparameters:\n    tmpDir: /tmp/entry-caret\n",
                '/tmp/entry-caret',
            ],
            // L2034 `$inIncludes = false` initial — tmpDir before any "includes:" marker stays captured.
            'tmpDir-only config without includes block works' => [
                "parameters:\n    tmpDir: /tmp/no-includes\n",
                '/tmp/no-includes',
            ],
            // L2138 `$insideParameters = false` initial — a tmpDir BEFORE the parameters block must NOT be captured.
            'tmpDir before parameters block is ignored' => [
                "tmpDir: /should/be/ignored\nparameters:\n    tmpDir: /real/tmp\n",
                '/real/tmp',
            ],
            // L2125 `$inIncludes = false` on exit — `includes:` followed by a top-level key must close the block.
            'top-level key after includes closes the section' => [
                "includes:\n    - a.neon\nother:\n    tmpDir: should-not-match\nparameters:\n    tmpDir: /tmp/exit-includes\n",
                '/tmp/exit-includes',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider neonAnchorAndFlagProvider
     */
    public function neon_parser_respects_anchors_and_initial_flags(string $contents, ?string $expectedTmpDir): void
    {
        $path = $this->writeNeon('anchors-' . uniqid('', true) . '.neon', $contents);
        $this->assertSame($expectedTmpDir, PhpstanCacheResolver::resolve($path));
    }

    /**
     * quoted include values must be unquoted before being resolved.
     *
     * @test
     */
    public function quoted_include_values_are_stripped_of_surrounding_quotes(): void
    {
        $base = $this->writeNeon('quoted-base.neon', "parameters:\n    tmpDir: /tmp/quoted\n");
        $childDouble = $this->writeNeon('quoted-child-double.neon', "includes:\n    - \"$base\"\n");
        $childSingle = $this->writeNeon('quoted-child-single.neon', "includes:\n    - '$base'\n");

        $this->assertSame('/tmp/quoted', PhpstanCacheResolver::resolve($childDouble));
        $this->assertSame('/tmp/quoted', PhpstanCacheResolver::resolve($childSingle));
    }

    /**
     * `ltrim($line)` to detect comments with leading whitespace, and the
     * exit-includes path relies on `ltrim($line)` to skip indented comments.
     *
     * Without ltrim, an indented `# comment` keeps its leading space as
     * `$trimmed[0]` and the comment check fails, breaking the iteration.
     *
     * @test
     */
    public function indented_comments_inside_parameters_are_skipped_without_aborting_the_parse(): void
    {
        $config = "parameters:\n"
            . "    # commented-out level\n"
            . "    # another comment\n"
            . "    tmpDir: /real/tmp\n";
        $path = $this->writeNeon('indented-comments.neon', $config);

        $this->assertSame('/real/tmp', PhpstanCacheResolver::resolve($path));
    }

    /**
     * `isTopLevelKey` must look at the very first character.
     *
     * @test
     */
    public function is_top_level_key_uses_the_first_character_strictly(): void
    {
        $reflection = new \ReflectionMethod(PhpstanCacheResolver::class, 'isTopLevelKey');
        $reflection->setAccessible(true);

        // No-indent first char ⇒ top level. Mutant L2202 looks at $line[1]
        // (which is 'a' for "parameters:") and still returns true — so
        // a string whose [1] is whitespace must distinguish:
        $this->assertTrue($reflection->invoke(null, 'parameters:'));
        // First char is space ⇒ NOT top level. Original: ctype_space(' ') true → !true = false → returns false.
        // Mutant L2202 looks at [1] ('a' in "  arameters"): ctype_space false → may pass.
        $this->assertFalse($reflection->invoke(null, '    tmpDir: x'));
        $this->assertFalse($reflection->invoke(null, "\ttmpDir: x"));
        // Adversarial: first char is non-space but [1] is space — mutant L2202
        // would say "indented" and return false. Original returns true.
        $this->assertTrue($reflection->invoke(null, 'p arameters: weird-but-top-level'));
        // L2215: $line[1] !== "\t" must be tested too. A line starting with
        // a single tab is NOT top level — both original and mutant agree.
        // What distinguishes them: a line whose [0] is non-space, non-tab,
        // and [1] is a tab. Original returns true; mutant L2215 says
        // $line[1] === "\t" so the second clause is false → returns false.
        $this->assertTrue($reflection->invoke(null, "x\tnot-indented"));
    }

    /**
     * Discriminating tests for the includes/parameters section-marker anchors.
     * The previous `neonAnchorAndFlagProvider` rows put the tmpDir in the entry
     * file itself, which `extractTmpDir` captures independently of the includes
     * block — so dropping the anchor did NOT change the result and the mutants
     * survived. These use a "sneaky" auxiliary file: its tmpDir reaches the
     * result ONLY if the (wrongly-anchored) marker opens the section.
     */

    /** @test */
    public function commented_includes_marker_does_not_open_the_section(): void
    {
        // Kills caret L80 `/^includes:/`: "# includes:" must not activate.
        $this->writeNeon('sneaky.neon', "parameters:\n    tmpDir: /tmp/sneaky\n");
        $entry = $this->writeNeon('caret-includes.neon', "# includes:\n    - sneaky.neon\n");

        $this->assertNull(PhpstanCacheResolver::resolve($entry));
    }

    /** @test */
    public function includes_marker_with_trailing_content_does_not_open_the_section(): void
    {
        // Kills dollar L80 `includes:\s*$`: "includes: junk" is not the marker.
        $this->writeNeon('sneaky.neon', "parameters:\n    tmpDir: /tmp/sneaky\n");
        $entry = $this->writeNeon('dollar-includes.neon', "includes: inline-junk\n    - sneaky.neon\n");

        $this->assertNull(PhpstanCacheResolver::resolve($entry));
    }

    /** @test */
    public function parameters_marker_with_trailing_content_does_not_open_the_block(): void
    {
        // Kills dollar L119 `parameters:\s*$`: "parameters: junk" must not open
        // the block, so the tmpDir below stays uncaptured.
        $path = $this->writeNeon('dollar-parameters.neon', "parameters: inline-junk\n    tmpDir: /should-not-capture\n");

        $this->assertNull(PhpstanCacheResolver::resolve($path));
    }

    /**
     * @test
     * Kills L85 `continue`->`break` on `!$inIncludes`. A pre-includes line must
     * NOT abort the scan: with `break` the loop stops at the first line and the
     * later `includes:` block (whose sole include carries the tmpDir) is never
     * parsed. The entry file has no own tmpDir, so the result depends entirely
     * on the include being reached.
     */
    public function content_before_the_includes_block_does_not_abort_the_scan(): void
    {
        $this->writeNeon('sneaky-precontent.neon', "parameters:\n    tmpDir: /tmp/precontent\n");
        $entry = $this->writeNeon(
            'pre-includes.neon',
            "services:\n    foo: bar\nincludes:\n    - sneaky-precontent.neon\n"
        );

        $this->assertSame('/tmp/precontent', PhpstanCacheResolver::resolve($entry));
    }

    /**
     * @test
     * Kills L87 caret on the entry regex `^\s+-\s+`. Dropping the caret lets a
     * mid-line " - " match anywhere, so a non-entry line like "fake: - sneaky"
     * would be mis-parsed as an include. The real include carries no tmpDir, so
     * only the (wrongly-matched) sneaky file would produce one.
     */
    public function mid_line_dash_is_not_treated_as_an_include_entry(): void
    {
        $this->writeNeon('real-noTmp.neon', "parameters:\n    level: 8\n");
        $this->writeNeon('sneaky-midline.neon', "parameters:\n    tmpDir: /tmp/midline\n");
        $entry = $this->writeNeon(
            'midline-dash.neon',
            "includes:\n    - real-noTmp.neon\nfake: - sneaky-midline.neon\n"
        );

        $this->assertNull(PhpstanCacheResolver::resolve($entry));
    }

    /**
     * @test
     * Kills L94 UnwrapLtrim in extractIncludes' exit branch. An indented comment
     * inside the includes block must keep the block open: without ltrim, its
     * leading space makes the comment check fail and the block closes early,
     * dropping the second include (the one carrying the tmpDir).
     */
    public function indented_comment_inside_includes_block_does_not_close_it(): void
    {
        $this->writeNeon('first-noTmp.neon', "parameters:\n    level: 8\n");
        $this->writeNeon('second-tmp.neon', "parameters:\n    tmpDir: /tmp/second-include\n");
        $entry = $this->writeNeon(
            'indented-comment-includes.neon',
            "includes:\n    - first-noTmp.neon\n    # a comment\n    - second-tmp.neon\n"
        );

        $this->assertSame('/tmp/second-include', PhpstanCacheResolver::resolve($entry));
    }

    /**
     * @test
     * Kills L98 `$inIncludes = false`->true on the exit-includes branch. A
     * top-level non-entry line must close the includes block; if the flag stays
     * true, a later indented " - " line under another section is wrongly parsed
     * as an include.
     */
    public function top_level_key_closes_includes_so_later_dash_lines_are_ignored(): void
    {
        $this->writeNeon('first-noTmp.neon', "parameters:\n    level: 8\n");
        $this->writeNeon('sneaky-afterexit.neon', "parameters:\n    tmpDir: /tmp/after-exit\n");
        $entry = $this->writeNeon(
            'exit-includes-flag.neon',
            "includes:\n    - first-noTmp.neon\ndummy: value\n    - sneaky-afterexit.neon\n"
        );

        $this->assertNull(PhpstanCacheResolver::resolve($entry));
    }

    /**
     * @test
     * Kills L112 `$insideParameters = false` initial value. An indented tmpDir
     * BEFORE any parameters block must not be captured; with the flag initialised
     * to true it would leak. The parameters block that follows has no tmpDir, so
     * a non-null result can only come from the leaked early line.
     */
    public function indented_tmpdir_before_any_parameters_block_is_not_captured(): void
    {
        $path = $this->writeNeon(
            'early-tmpdir.neon',
            "    tmpDir: /tmp/early-leak\nparameters:\n    level: 8\n"
        );

        $this->assertNull(PhpstanCacheResolver::resolve($path));
    }

    /**
     * @test
     * Kills L119 caret on `^parameters:\s*$`. Without the caret, a top-level key
     * ending in "parameters:" (e.g. "moreparameters:") matches as a substring and
     * wrongly opens the block. The genuine parameters tmpDir comes first, the
     * decoy last, so only the mutant surfaces the decoy value.
     */
    public function top_level_key_ending_in_parameters_does_not_open_the_block(): void
    {
        $path = $this->writeNeon(
            'moreparameters.neon',
            "parameters:\n    tmpDir: /right\nmoreparameters:\n    tmpDir: /wrong\n"
        );

        $this->assertSame('/right', PhpstanCacheResolver::resolve($path));
    }

    /** Where a relative tmpDir declared by a .neon of the sandbox root is. */
    private function inSandbox(string $relative): string
    {
        return realpath($this->sandbox) . '/' . $relative;
    }

    private function writeNeon(string $name, string $content): string
    {
        $path = $this->sandbox . '/' . $name;
        file_put_contents($path, $content);
        $this->paths[] = $path;
        return $path;
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
