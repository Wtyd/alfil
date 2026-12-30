<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Hooks\BraceExpander;
use Wtyd\Alfil\Hooks\PatternMatcher;

/**
 * Direct unit tests for PatternMatcher extracted from HookRunner.
 * Tests each method independently without full HookRunner setup.
 */
class PatternMatcherTest extends UnitTestCase
{
    private PatternMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new PatternMatcher();
    }

    /** @test */
    public function globToRegex_simple_star()
    {
        $regex = $this->matcher->globToRegex('src/*.php');
        $this->assertMatchesRegularExpression($regex, 'src/File.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'src/sub/File.php');
    }

    /** @test */
    public function globToRegex_doublestar_between_slashes()
    {
        $regex = $this->matcher->globToRegex('src/**/File.php');
        $this->assertMatchesRegularExpression($regex, 'src/File.php');         // zero dirs
        $this->assertMatchesRegularExpression($regex, 'src/a/File.php');       // one dir
        $this->assertMatchesRegularExpression($regex, 'src/a/b/c/File.php');   // multiple dirs
    }

    /** @test */
    public function globToRegex_doublestar_at_end()
    {
        $regex = $this->matcher->globToRegex('src/**');
        $this->assertMatchesRegularExpression($regex, 'src/File.php');
        $this->assertMatchesRegularExpression($regex, 'src/a/b/File.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'vendor/File.php');
    }

    /**
     * @test
     * Exercises the `leftEndsSlash && !rightStartsSlash` branch (line 123) with
     * a NON-EMPTY suffix — the only existing coverage of it uses `src/**` whose
     * right side is empty, so the ordering and both operands are invisible.
     * Kills L123 Concat `'.*' . $right`→`$right . '.*'` (a 'src/FooTest.php' would
     * stop matching) and ConcatOperandRemoval dropping `$right` (a bare
     * 'src/README.md' would start matching).
     */
    public function globToRegex_doublestar_before_suffix_without_trailing_slash()
    {
        $regex = $this->matcher->globToRegex('src/**Test.php');

        // Correct semantics: anything under src/ whose path ends in Test.php.
        $this->assertMatchesRegularExpression($regex, 'src/FooTest.php');
        $this->assertMatchesRegularExpression($regex, 'src/a/b/BarTest.php');
        // Suffix must be honoured (kills the operand-removal mutant).
        $this->assertDoesNotMatchRegularExpression($regex, 'src/README.md');
        // Suffix must stay anchored at the end (kills the reorder mutant, which
        // would produce `src/Test.php.*` and match trailing garbage).
        $this->assertDoesNotMatchRegularExpression($regex, 'src/Test.phpX');
    }

    /** @test */
    public function globToRegex_doublestar_at_start()
    {
        $regex = $this->matcher->globToRegex('**/*.php');
        $this->assertMatchesRegularExpression($regex, 'File.php');
        $this->assertMatchesRegularExpression($regex, 'src/File.php');
        $this->assertMatchesRegularExpression($regex, 'src/a/b/File.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'File.txt');
    }

    /** @test */
    public function globToRegex_doublestar_alone()
    {
        $regex = $this->matcher->globToRegex('**');
        $this->assertMatchesRegularExpression($regex, 'anything');
        $this->assertMatchesRegularExpression($regex, 'src/a/b/c.php');
    }

    /** @test */
    public function globToRegex_multiple_doublestars()
    {
        $regex = $this->matcher->globToRegex('src/**/models/**/User.php');
        $this->assertMatchesRegularExpression($regex, 'src/models/User.php');
        $this->assertMatchesRegularExpression($regex, 'src/app/models/v2/User.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'vendor/models/User.php');
    }

    /** @test */
    public function globToRegex_question_mark()
    {
        $regex = $this->matcher->globToRegex('src/?.php');
        $this->assertMatchesRegularExpression($regex, 'src/A.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'src/AB.php');
        $this->assertDoesNotMatchRegularExpression($regex, 'src//.php');
    }

    /** @test */
    public function fileMatchesPattern_without_doublestar_uses_fnm_pathname()
    {
        $this->assertTrue($this->matcher->fileMatchesPattern('src/File.php', 'src/*.php'));
        $this->assertFalse($this->matcher->fileMatchesPattern('src/sub/File.php', 'src/*.php'));
    }

    /** @test */
    public function fileMatchesPattern_with_doublestar_uses_regex()
    {
        $this->assertTrue($this->matcher->fileMatchesPattern('src/sub/File.php', 'src/**/*.php'));
        $this->assertFalse($this->matcher->fileMatchesPattern('vendor/File.php', 'src/**/*.php'));
    }

    /** @test */
    public function matchesBranch_empty_branch_returns_false()
    {
        $this->assertFalse($this->matcher->matchesBranch('', ['main'], []));
    }

    /**
     * @test
     * branch with empty include patterns would evaluate `$matched =
     * empty([]) = true` and eventually return true. The early-return for
     * empty branch must be preserved.
     */
    public function matchesBranch_empty_branch_returns_false_even_with_empty_patterns()
    {
        $this->assertFalse($this->matcher->matchesBranch('', [], []));
    }

    /** @test */
    public function matchesBranch_exact_match()
    {
        $this->assertTrue($this->matcher->matchesBranch('main', ['main'], []));
    }

    /** @test */
    public function matchesBranch_fnmatch_pattern()
    {
        $this->assertTrue($this->matcher->matchesBranch('feature/login', ['feature/*'], []));
    }

    /** @test */
    public function matchesBranch_no_match()
    {
        $this->assertFalse($this->matcher->matchesBranch('hotfix/x', ['feature/*', 'main'], []));
    }

    /** @test */
    public function matchesBranch_empty_includes_matches_all()
    {
        $this->assertTrue($this->matcher->matchesBranch('anything', [], []));
    }

    /** @test */
    public function matchesBranch_exclude_prevails()
    {
        $this->assertFalse($this->matcher->matchesBranch('release/beta', ['release/*'], ['release/beta*']));
    }

    /** @test */
    public function matchesBranch_exclude_exact_prevails()
    {
        $this->assertFalse($this->matcher->matchesBranch('main', ['main'], ['main']));
    }

    /** @test */
    public function matchesBranch_include_matches_exclude_does_not()
    {
        $this->assertTrue($this->matcher->matchesBranch('release/v2', ['release/*'], ['release/beta*']));
    }

    /** @test */
    public function matchesBranch_empty_include_with_exclude()
    {
        // Empty include = match all → then exclude kicks in
        $this->assertFalse($this->matcher->matchesBranch('temp', [], ['temp']));
        $this->assertTrue($this->matcher->matchesBranch('main', [], ['temp']));
    }

    /** @test */
    public function matchesFiles_empty_files_returns_false()
    {
        $this->assertFalse($this->matcher->matchesFiles([], ['src/*.php'], []));
    }

    /** @test */
    public function matchesFiles_matching_file()
    {
        $this->assertTrue($this->matcher->matchesFiles(['src/Foo.php'], ['src/*.php'], []));
    }

    /** @test */
    public function matchesFiles_no_matching_file()
    {
        $this->assertFalse($this->matcher->matchesFiles(['vendor/auto.php'], ['src/*.php'], []));
    }

    /** @test */
    public function matchesFiles_excluded_file()
    {
        $this->assertFalse($this->matcher->matchesFiles(['src/Foo.php'], ['src/*.php'], ['src/Foo.php']));
    }

    /** @test */
    public function matchesFiles_one_excluded_one_not()
    {
        $this->assertTrue($this->matcher->matchesFiles(
            ['src/Excluded.php', 'src/Allowed.php'],
            ['src/*.php'],
            ['src/Excluded.php']
        ));
    }

    /** @test */
    public function matchesFiles_all_excluded()
    {
        $this->assertFalse($this->matcher->matchesFiles(
            ['src/A.php', 'src/B.php'],
            ['src/*.php'],
            ['src/*.php']
        ));
    }

    /** @test */
    public function matchesFiles_empty_includes_matches_all_then_excludes()
    {
        // Empty includes = all match → then exclude applies
        $this->assertFalse($this->matcher->matchesFiles(['vendor/x.php'], [], ['vendor/*.php']));
        $this->assertTrue($this->matcher->matchesFiles(['src/x.php'], [], ['vendor/*.php']));
    }

    /** @test */
    public function matchesFiles_with_doublestar_pattern()
    {
        $this->assertTrue($this->matcher->matchesFiles(['src/a/b/File.php'], ['src/**/*.php'], []));
        $this->assertFalse($this->matcher->matchesFiles(['vendor/File.php'], ['src/**/*.php'], []));
    }

    /** @test */
    public function matchesFiles_continues_past_non_matching_files_to_find_a_match()
    {
        $this->assertTrue($this->matcher->matchesFiles(
            ['vendor/auto.php', 'src/Real.php'],
            ['src/*.php'],
            []
        ));
    }

    /**
     * @test
     * @dataProvider globToRegexExactProvider
     */
    public function globToRegex_produces_exact_regex(string $pattern, string $expected)
    {
        $this->assertSame($expected, $this->matcher->globToRegex($pattern));
    }

    public function globToRegexExactProvider(): array
    {
        return [
            'single star'                   => ['src/*.php', '#^src/[^/]*\.php$#'],
            'doublestar between slashes'    => ['src/**/File.php', '#^src(?:/.+/|/)File\.php$#'],
            'doublestar at end'             => ['src/**', '#^src/.*$#'],
            'doublestar at start'           => ['**/*.php', '#^(?:.*/)?[^/]*\.php$#'],
            'doublestar alone'              => ['**', '#^.*$#'],
            'question mark'                 => ['src/?.php', '#^src/[^/]\.php$#'],
            'pattern ending in slash'       => ['src/**/', '#^src(?:/.+/|/)$#'],
            'doublestar then slash no left' => ['a**/b', '#^a(?:.*/)?b$#'],
            'doublestar no slashes'         => ['a**b', '#^a.*b$#'],
        ];
    }

    /** @test */
    public function globToRegex_doublestar_then_slash_matches_zero_dirs()
    {
        $regex = $this->matcher->globToRegex('a**/b');

        $this->assertMatchesRegularExpression($regex, 'ab');
        $this->assertMatchesRegularExpression($regex, 'ax/b');
    }

    /**
     * @test
     * @dataProvider braceFilePatternProvider
     * Alternation `{a,b}` is documented in glob-syntax.md; fnmatch has no brace
     * support, so a pattern with braces never matched anything.
     */
    public function fileMatchesPattern_expands_braces(string $pattern, string $file, bool $expected)
    {
        $this->assertSame($expected, $this->matcher->fileMatchesPattern($file, $pattern));
    }

    public function braceFilePatternProvider(): array
    {
        return [
            // Reported cases and the examples of the docs
            'suffix, fnmatch path'                => ['composer.{json,lock}', 'composer.json', true],
            'suffix, second alternative'          => ['composer.{json,lock}', 'composer.lock', true],
            'suffix, no alternative matches'      => ['composer.{json,lock}', 'composer.phar', false],
            'with doublestar, deep file'          => ['**/*.{js,ts,vue,json}', 'src/a/b.vue', true],
            'with doublestar, root file'          => ['**/*.{js,ts,vue,json}', 'package.json', true],
            'with doublestar, other extension'    => ['**/*.{js,ts,vue,json}', 'src/a/b.php', false],
            'with star'                           => ['*.{js,vue}', 'a.vue', true],
            'star does not cross / after expand'  => ['*.{js,vue}', 'src/a.vue', false],
            'front-end example of the docs'       => ['**/*.{js,ts,jsx,tsx,vue}', 'resources/js/App.tsx', true],
            // Position of the group
            'middle of the path'                  => ['src/{a,b}/*.php', 'src/b/X.php', true],
            'middle of the path, other dir'       => ['src/{a,b}/*.php', 'src/c/X.php', false],
            'prefix with doublestar'              => ['{src,app}/**', 'app/Http/X.php', true],
            'prefix with doublestar, other root'  => ['{src,app}/**', 'tests/X.php', false],
            // Several groups and nesting
            'cartesian product, first x second'   => ['{src,app}/*.{php,inc}', 'app/X.inc', true],
            'cartesian product, no combination'   => ['{src,app}/*.{php,inc}', 'app/X.js', false],
            'nested group'                        => ['*.{php,{js,ts}}', 'a.ts', true],
            'nested group, outer alternative'     => ['*.{php,{js,ts}}', 'a.php', true],
            'doublestar inside an alternative'    => ['{src/**,tests}/*.php', 'src/a/b/X.php', true],
            'doublestar alternative, flat other'  => ['{src/**,tests}/*.php', 'tests/X.php', true],
            'doublestar alternative, flat only'   => ['{src/**,tests}/*.php', 'tests/a/X.php', false],
            // Empty and single alternatives
            'empty alternative, base'             => ['.env{,.local}', '.env', true],
            'empty alternative, suffix'           => ['.env{,.local}', '.env.local', true],
            'empty alternative, other suffix'     => ['.env{,.local}', '.env.testing', false],
            'single element stays literal'        => ['{a}.php', '{a}.php', true],
            'single element is not expanded'      => ['{a}.php', 'a.php', false],
            'single element next to a real group' => ['{a}/*.{php,inc}', '{a}/X.inc', true],
            // Broken or escaped syntax stays literal
            'unclosed brace is literal'           => ['src/{a,b.php', 'src/{a,b.php', true],
            'unclosed brace is not expanded'      => ['src/{a,b.php', 'src/a', false],
            'escaped comma is not a separator'    => ['{a\,b,c}.txt', 'a,b.txt', true],
            'escaped comma, other alternative'    => ['{a\,b,c}.txt', 'c.txt', true],
            'escaped comma, half is not a match'  => ['{a\,b,c}.txt', 'b.txt', false],
            'escaped braces are literal'          => ['\{a,b\}.txt', '{a,b}.txt', true],
            'escaped braces are not expanded'     => ['\{a,b\}.txt', 'a.txt', false],
            'brace inside a class is a character' => ['file[{,].txt', 'file,.txt', true],
            'class next to a real group'          => ['[ab].{php,inc}', 'b.inc', true],
            // Without braces nothing changes
            'no braces, fnmatch'                  => ['src/*.php', 'src/X.php', true],
            'no braces, doublestar'               => ['src/**/*.php', 'src/a/X.php', true],
            'no braces, no match'                 => ['src/*.php', 'src/a/X.php', false],
        ];
    }

    /**
     * @test
     * @dataProvider braceExpansionProvider
     * @param string[] $expected
     * The expansion, not the match: what fnmatch does next with an unclosed
     * class or a `]` first in one differs between glibc and the fnmatch PHP
     * ships on Windows.
     */
    public function brace_expansion_scans_character_classes(string $pattern, array $expected)
    {
        $this->assertSame($expected, (new BraceExpander())->expand($pattern));
    }

    public function braceExpansionProvider(): array
    {
        return [
            'unclosed class at the end'        => ['{a,b}[', ['a[', 'b[']],
            'negated unclosed class at the end' => ['{a,b}[!', ['a[!', 'b[!']],
            'closing bracket first in a class' => ['{x,[]a]}.txt', ['x.txt', '[]a].txt']],
            // A class whose first character is `]`: the braces inside it are characters
            'class that starts with ]'         => ['[]{a,b}]', ['[]{a,b}]']],
            'negated with !, starts with ]'    => ['[!]{a,b}]', ['[!]{a,b}]']],
            'negated with ^, starts with ]'    => ['[^]{a,b}]', ['[^]{a,b}]']],
            // A class of one character, which is one of the group's
            'class of one character, a brace'  => ['[{]a,b}', ['[{]a,b}']],
            'class of one character at the end' => ['{a,[}]', ['{a,[}]']],
            // An escape takes the character after it, and only that one
            'group right after an escaped brace' => ['\{{a,b}', ['\{a', '\{b']],
            'only the opening brace is escaped' => ['\{a,b}', ['\{a,b}']],
            'comma right after an escaped character' => ['{\a,b}', ['\a', 'b']],
            'backslash at the end of an open group' => ['{a\\', ['{a\\']],
            // An alternative written twice gives its pattern once
            'repeated alternative'             => ['{a,a,b}', ['a', 'b']],
        ];
    }

    /** @test exclude-files shares the matcher: a brace pattern there excludes as well. */
    public function matchesFiles_expands_braces_in_include_and_exclude_patterns()
    {
        $files = ['composer.lock', 'src/App.vue'];

        $this->assertTrue($this->matcher->matchesFiles($files, ['**/*.{vue,lock}']));
        $this->assertFalse($this->matcher->matchesFiles($files, ['**/*.{vue,lock}'], ['{composer.*,src/**}']));
        $this->assertTrue($this->matcher->matchesFiles($files, ['**/*.{vue,lock}'], ['composer.{json,lock}']));
    }

    /**
     * @test
     * @dataProvider braceBranchPatternProvider
     * The operators table of glob-syntax.md lists `{a,b,c}` for branch patterns too.
     */
    public function matchesBranch_expands_braces(array $include, array $exclude, string $branch, bool $expected)
    {
        $this->assertSame($expected, $this->matcher->matchesBranch($branch, $include, $exclude));
    }

    public function braceBranchPatternProvider(): array
    {
        return [
            'include alternative'          => [['{main,master}'], [], 'master', true],
            'include, no alternative'      => [['{main,master}'], [], 'develop', false],
            'include with star'            => [['{release,hotfix}/*'], [], 'hotfix/a/b', true],
            'exclude alternative prevails' => [['*'], ['{main,master}'], 'main', false],
            'exclude, other branch'        => [['*'], ['{main,master}'], 'feature/x', true],
            'literal brace branch name'    => [['feat/{x}'], [], 'feat/{x}', true],
        ];
    }
}
