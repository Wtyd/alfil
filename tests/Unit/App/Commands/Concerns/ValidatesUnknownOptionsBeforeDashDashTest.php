<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Tests\Utils\TestCase\UnitTestCase;

/**
 * Unit tests for the BUG-21 concern. Cover the adversarial casillas of the
 * decision table that don't fit cleanly into the system-level tests of
 * JobCommandTest: malformed tokens, clustering, `=` inside values, dedupe.
 *
 * The double drives the concern via a synthetic `ArgvInput`, matching the
 * production path (the trait reads tokens from `$this->input`, not from
 * `$_SERVER['argv']`).
 */
class ValidatesUnknownOptionsBeforeDashDashTest extends UnitTestCase
{
    private const BIN = ['githooks', 'job', 'phpcs_src'];

    /** @test */
    public function returns_true_when_no_args_present(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertTrue($double->call(self::BIN));
        $this->assertSame([], $double->errLines);
    }

    /** @test */
    public function returns_true_for_known_long_option_with_value(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertTrue($double->call(array_merge(self::BIN, ['--config=/tmp/x.php'])));
        $this->assertSame([], $double->errLines);
    }

    /** @test */
    public function returns_true_for_known_long_option_without_value(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['dry-run' => null]);

        $this->assertTrue($double->call(array_merge(self::BIN, ['--dry-run'])));
        $this->assertSame([], $double->errLines);
    }

    /** @test */
    public function returns_false_on_unknown_long_option_with_value(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertFalse($double->call(array_merge(self::BIN, ['--foo=bar', '--config=/tmp/x.php'])));
        $this->assertContains('The "--foo" option does not exist.', $double->errLines);
    }

    /** @test */
    public function returns_false_on_unknown_long_option_without_value(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertFalse($double->call(array_merge(self::BIN, ['--foo'])));
        $this->assertContains('The "--foo" option does not exist.', $double->errLines);
    }

    /** @test */
    public function returns_false_on_unknown_short_option(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertFalse($double->call(array_merge(self::BIN, ['-x'])));
        $this->assertContains('The "-x" option does not exist.', $double->errLines);
    }

    /** @test */
    public function returns_true_for_known_short_option(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['verbose' => 'v']);

        $this->assertTrue($double->call(array_merge(self::BIN, ['-v'])));
        $this->assertSame([], $double->errLines);
    }

    /**
     * Adversarial — every char in a short-option cluster is checked.
     * `-vvv` (all known) passes; `-vxz` (with unknowns) reports `-x` and `-z`.
     *
     * @test
     */
    public function short_option_cluster_validates_each_char(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['verbose' => 'v']);

        $this->assertTrue($double->call(array_merge(self::BIN, ['-vvv'])));
        $this->assertSame([], $double->errLines);

        $double->errLines = [];
        $this->assertFalse($double->call(array_merge(self::BIN, ['-vxz'])));
        $this->assertContains('The "-x" option does not exist.', $double->errLines);
        $this->assertContains('The "-z" option does not exist.', $double->errLines);
    }

    /**
     * Adversarial — tokens after `--` are passthrough; their names are
     * irrelevant, even if they look like unknown options.
     *
     * @test
     */
    public function tokens_after_dash_dash_are_ignored(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertTrue($double->call(array_merge(self::BIN, [
            '--config=/tmp/x.php',
            '--',
            '--filter=Foo', '--invalid-flag', '-z',
        ])));
        $this->assertSame([], $double->errLines);
    }

    /** @test */
    public function reports_all_unknown_options_in_one_pass(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertFalse($double->call(array_merge(self::BIN, ['--foo', '--bar'])));
        $this->assertContains('The "--foo" option does not exist.', $double->errLines);
        $this->assertContains('The "--bar" option does not exist.', $double->errLines);
    }

    /** @test */
    public function duplicate_unknown_options_are_reported_once(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertFalse($double->call(array_merge(self::BIN, ['--foo', '--foo'])));
        $this->assertSame(['The "--foo" option does not exist.'], $double->errLines);
    }

    /**
     * Adversarial — orphan `--` at the end of the line means "no args after",
     * not an unknown option.
     *
     * @test
     */
    public function dash_dash_orphan_is_not_reported_as_unknown(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertTrue($double->call(array_merge(self::BIN, ['--'])));
        $this->assertSame([], $double->errLines);
    }

    /**
     * Adversarial — value with internal `=` (path with `=` chars). Only the
     * option name before the first `=` is looked up.
     *
     * @test
     */
    public function long_option_value_with_internal_equals_is_handled(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertTrue($double->call(array_merge(self::BIN, ['--config=path/with=equals'])));
        $this->assertSame([], $double->errLines);
    }

    /**
     * An argument the command has no place for used to pass ("positional args
     * are the host command's responsibility"), but no host command looked at
     * it: Symfony stopped binding there and every option typed after it was
     * dropped without a word.
     *
     * @test
     */
    public function an_argument_the_command_has_no_place_for_is_refused(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(['config' => null]);

        $this->assertFalse($double->call(array_merge(self::BIN, ['extra_positional', '--config=/tmp/x.php'])));
        $this->assertCount(1, $double->errLines);
        $this->assertStringStartsWith('Too many arguments', $double->errLines[0]);
    }

    /**
     * @test
     * @dataProvider linesThatDoNotBind
     *
     * Everything Symfony cannot bind before `--` is refused with Symfony's own
     * message — whatever the position of the token, because what comes after
     * it is exactly what used to get lost.
     *
     * @param string[] $args
     */
    public function a_line_that_does_not_bind_is_refused(array $args, string $expectedError, bool $variadic = false): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(
            ['config' => null, 'format' => null],
            ['dry-run', 'fail-fast'],
            $variadic
        );

        $this->assertFalse($double->call(array_merge(self::BIN, $args)));
        $this->assertSame([$expectedError], $double->errLines);
    }

    /**
     * @return array<string, array{0: string[], 1: string, 2?: bool}>
     */
    public function linesThatDoNotBind(): array
    {
        $noValue = 'The "--dry-run" option does not accept a value.';
        $tooMany = 'Too many arguments to "job" command, expected arguments "name".';

        return [
            'flag=1 · alone'                => [['--dry-run=1'], $noValue],
            'flag=1 · first'                => [['--dry-run=1', '--config=x.php', '--format=json'], $noValue],
            'flag=1 · middle'               => [['--config=x.php', '--dry-run=1', '--format=json'], $noValue],
            'flag=1 · last'                 => [['--config=x.php', '--format=json', '--dry-run=1'], $noValue],
            'flag=true'                     => [['--dry-run=true'], $noValue],
            'flag=0'                        => [['--dry-run=0'], $noValue],
            'flag= (empty value)'           => [['--dry-run='], $noValue],
            'flag=1 with a variadic argument' => [['other', '--dry-run=1'], $noValue, true],
            'second flag is the offender'   => [['--dry-run', '--fail-fast=1'], 'The "--fail-fast" option does not accept a value.'],
            'only the first is reported'    => [['--dry-run=1', '--fail-fast=1'], $noValue],
            'extra argument · first'        => [['extra', '--config=x.php'], $tooMany],
            'extra argument · last'         => [['--config=x.php', 'extra'], $tooMany],
            'flag followed by a value'      => [['--dry-run', '1', '--config=x.php'], $tooMany],
            'flag=1 before the separator'   => [['--dry-run=1', '--', '--anything'], $noValue],
        ];
    }

    /**
     * @test
     * @dataProvider linesThatBind
     *
     * @param string[] $args
     */
    public function a_line_that_binds_passes(array $args, bool $variadic = false): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(
            ['config' => null, 'format' => null],
            ['dry-run', 'fail-fast'],
            $variadic
        );

        $this->assertTrue($double->call(array_merge(self::BIN, $args)));
        $this->assertSame([], $double->errLines);
    }

    /**
     * @return array<string, array{0: string[], 1?: bool}>
     */
    public function linesThatBind(): array
    {
        return [
            'nothing'                               => [[]],
            'flag'                                  => [['--dry-run']],
            'two flags'                             => [['--dry-run', '--fail-fast']],
            'value option with ='                   => [['--config=x.php']],
            'value option, value as next token'     => [['--config', 'x.php']],
            'value option with an empty value'      => [['--format=']],
            'value option with no value, then flag' => [['--format', '--dry-run']],
            'value that looks like a flag value'    => [['--config=--dry-run=1']],
            'several names on a variadic argument'  => [['other', 'third', '--dry-run'], true],
            // After `--` nothing is ours: a flag with a value there is the tool's business.
            'flag=1 after the separator'            => [['--config=x.php', '--', '--dry-run=1', 'extra']],
            'extra argument after the separator'    => [['--', 'extra', 'more']],
        ];
    }

    /**
     * @test
     * @dataProvider negations
     *
     * Symfony does not define `--no-ansi` as an option: it is the negation of
     * `--ansi`. Asking only "is there an option called no-ansi" answers no, and
     * the three execution commands refused a global option the help lists.
     *
     * @param string[] $args
     */
    public function a_negation_is_an_option_only_where_the_option_is_negatable(array $args, ?string $expectedError): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble(
            ['config' => null],
            ['dry-run'],
            false,
            ['ansi']
        );

        $this->assertSame($expectedError === null, $double->call(array_merge(self::BIN, $args)));
        $this->assertSame($expectedError === null ? [] : [$expectedError], $double->errLines);
    }

    /**
     * @return array<string, array{0: string[], 1: ?string}>
     */
    public function negations(): array
    {
        return [
            'the negation'                        => [['--no-ansi'], null],
            'the option itself'                   => [['--ansi'], null],
            'the negation among other options'    => [['--config=x.php', '--no-ansi', '--dry-run'], null],
            'the negation given a value'          => [['--no-ansi=1'], 'The "--no-ansi" option does not accept a value.'],
            'the option given a value'            => [['--ansi=1'], 'The "--ansi" option does not accept a value.'],
            'negation of a flag that has none'    => [['--no-dry-run'], 'The "--no-dry-run" option does not exist.'],
            'negation of an option with a value'  => [['--no-config'], 'The "--no-config" option does not exist.'],
            'negation of nothing'                 => [['--no-such-thing'], 'The "--no-such-thing" option does not exist.'],
            'a bare --no-'                        => [['--no-'], 'The "--no-" option does not exist.'],
        ];
    }

    /** @test */
    public function input_contains_dash_dash_separator_detects_token(): void
    {
        $double = new ValidatesUnknownOptionsBeforeDashDashCommandDouble();

        $this->assertTrue($double->callDashDashCheck(array_merge(self::BIN, ['--', 'after'])));
        $this->assertFalse($double->callDashDashCheck(array_merge(self::BIN, ['--config=X'])));
    }
}
