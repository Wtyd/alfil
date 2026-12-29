<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Utils\Platform;
use Wtyd\Alfil\Utils\ShellArgument;

/**
 * A file name that reaches a job's command line from outside — git, `--files`,
 * an agent's hook event — is one argument, whatever characters it carries.
 *
 * Invariant: `sh` hands the quoted name to the command as exactly one
 * argument, byte for byte, and runs nothing else.
 *
 * Factor table: tests/Unit/Execution/factors-input-files.md
 * (section "Nombres de fichero con metacaracteres de shell").
 */
class ShellArgumentTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider namesTheShellReadsAsTheyAre
     *
     * A name made of characters the shell gives no meaning to is left alone:
     * the generated command reads as it always did.
     */
    public function it_leaves_a_plain_name_untouched(string $name): void
    {
        $this->assertSame($name, ShellArgument::quote($name));
    }

    /** @return array<string, array{0: string}> */
    public function namesTheShellReadsAsTheyAre(): array
    {
        return [
            'relative path'         => ['src/Foo.php'],
            'absolute path'         => ['/var/www/app/src/Foo.php'],
            'dots and dashes'       => ['./src/../src/my-file.v2.php'],
            'underscore and digits' => ['src/Foo_Bar2.php'],
            'plus, at, colon'       => ['src/a+b@c:d.php'],
            // `%` expands a variable in cmd.exe, so there the name is quoted.
            'comma, percent, equals' => [Platform::isWindows() ? 'src/a,b=d.php' : 'src/a,b%c=d.php'],
            'windows drive'         => ['C:/app/src/Foo.php'],
        ];
    }

    /**
     * @test
     * @dataProvider quotedForms
     */
    public function it_wraps_any_other_name_in_single_quotes(string $name, string $quoted): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The POSIX quoting; cmd.exe has its own.');
        }

        $this->assertSame($quoted, ShellArgument::quote($name));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function quotedForms(): array
    {
        return [
            'empty'                    => ['', "''"],
            'space'                    => ['src/con espacio/X.php', "'src/con espacio/X.php'"],
            'command substitution'     => ['src/q$(touch pwned).php', "'src/q\$(touch pwned).php'"],
            'single quote in the middle' => ["src/it's.php", "'src/it'\\''s.php'"],
            'single quote first'       => ["'a", "''\\''a'"],
            'single quote last'        => ["a'", "'a'\\'''"],
            'only a single quote'      => ["'", "''\\'''"],
            'glob'                     => ['src/*.php', "'src/*.php'"],
            'leading tilde'            => ['~/x.php', "'~/x.php'"],
            'non-ASCII'                => ['src/ñandú.php', "'src/ñandú.php'"],
        ];
    }

    /**
     * @test
     * @dataProvider hostileNames
     *
     * The invariant, on the real shell: one argument, the very bytes, and
     * nothing else executed. `set --` shows how many arguments the name became;
     * a name that ran its payload would leave the witness file behind.
     */
    public function the_shell_hands_the_quoted_name_over_as_one_argument(string $name): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Runs through /bin/sh.');
        }
        $dir = sys_get_temp_dir() . '/alfil-shellarg-' . getmypid();
        mkdir($dir);
        $name = str_replace('{witness}', "$dir/pwned", $name);
        $out = "$dir/out";

        try {
            $command = 'set -- ' . ShellArgument::quote($name) . '; printf \'%s|%s\' "$#" "$1" > ' . $out;
            // Not escapeshellarg(): under a locale that is not UTF-8 it drops the letters outside ASCII.
            $script = "'" . str_replace("'", "'\\''", $command) . "'";
            exec('cd ' . escapeshellarg($dir) . " && sh -c $script 2>&1", $ignored, $exitCode);

            $this->assertSame(0, $exitCode);
            $this->assertSame('1|' . $name, file_get_contents($out));
            $this->assertFileDoesNotExist("$dir/pwned");
        } finally {
            @unlink($out);
            @unlink("$dir/pwned");
            rmdir($dir);
        }
    }

    /** @return array<string, array{0: string}> */
    public function hostileNames(): array
    {
        return [
            'plain (control)'             => ['src/Foo.php'],
            'empty'                       => [''],
            'space'                       => ['src/con espacio/X.php'],
            'tab and newline'             => ["src/a\tb\nc.php"],
            'command substitution'        => ['src/q$(touch {witness}).php'],
            'backticks'                   => ['src/q`touch {witness}`.php'],
            'variable'                    => ['src/$HOME.php'],
            'semicolon'                   => ['src/a;touch {witness};b.php'],
            'ampersand'                   => ['src/a&touch {witness}&b.php'],
            'pipe'                        => ['src/a|touch {witness}'],
            'redirection'                 => ['src/a>{witness}'],
            'parentheses'                 => ['src/Foo (copy).php'],
            'braces and brackets'         => ['src/{a,b}[0-9].php'],
            'glob'                        => ['*'],
            'leading tilde'               => ['~'],
            'leading hash'                => ['#not-a-comment.php'],
            'exclamation mark'            => ['src/a!b.php'],
            'double quote'                => ['src/a"b.php'],
            'backslash'                   => ['src/a\\b.php'],
            'backslash last'              => ['src/a\\'],
            'single quote in the middle'  => ["src/it's.php"],
            'single quote first'          => ["'; touch {witness}; '"],
            'single quote last'           => ["a'"],
            'only single quotes'          => ["'''"],
            'quote, then a substitution'  => ["a'\$(touch {witness})'b"],
            'non-ASCII'                   => ['src/ñandú.php'],
            'leading dash'                => ['-rf.php'],
            'everything at once'          => ["a b'c\"d\$(touch {witness})`e`;f&g|h>i*j?k\\l\tm"],
        ];
    }

    /**
     * @test
     * @dataProvider argumentsForCmd
     *
     * The quoting for cmd.exe, which any system can compute. That cmd.exe
     * reads it back as the same name is checked where there is one:
     * tests/Unit/Windows/ShellOnWindowsTest.php.
     */
    public function the_quoting_for_cmd_takes_what_cmd_expands_out_of_the_quotes(string $argument, string $quoted): void
    {
        $this->assertSame($quoted, ShellArgument::quoteForCmd($argument));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function argumentsForCmd(): array
    {
        return [
            'nothing special'          => ['src/Foo.php', '"src/Foo.php"'],
            'space'                    => ['src/my file.php', '"src/my file.php"'],
            'ampersand and brackets'   => ['a&b (1).php', '"a&b (1).php"'],
            'one percent'              => ['src/100%.php', '"src/100"^%".php"'],
            'a variable'               => ['%PATH%', '""^%"PATH"^%""'],
            'exclamation'              => ['hey!.php', '"hey"^!".php"'],
            'caret'                    => ['a^b.php', '"a"^^"b.php"'],
            'double quote'             => ['say "hi"', '"say ""hi"""'],
            'backslash inside'         => ['src\\Foo.php', '"src\\Foo.php"'],
            'backslash at the end'     => ['C:\\my dir\\', '"C:\\my dir\\\\"'],
            'two backslashes at the end' => ['dir\\\\', '"dir\\\\\\\\"'],
            'every one of them'        => ['%a!^"', '""^%"a"^!""^^""""'],
            'empty'                    => ['', '""'],
        ];
    }
}
