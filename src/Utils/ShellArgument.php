<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Utils;

/**
 * A value that enters a shell command line as exactly one argument.
 *
 * For the file names a run receives from outside the configuration — git,
 * `--files`, an agent's hook event. Concatenated as they came, a name with a
 * space was two arguments, one with a parenthesis a syntax error, and one with
 * `$(…)` or `;` a command the shell executed.
 */
final class ShellArgument
{
    /** Characters the POSIX shell gives no meaning to, wherever they appear. */
    private const PLAIN_POSIX = '#^[A-Za-z0-9_./:@%+=,-]+$#';

    /** The same for cmd.exe: `\` separates directories there and `%` expands variables. */
    private const PLAIN_WINDOWS = '#^[A-Za-z0-9_./\\\\:@+=,-]+$#';

    /**
     * A name made only of plain characters is returned as it is, so the
     * generated command reads as it always did; any other is quoted.
     */
    public static function quote(string $argument): string
    {
        if (Platform::isWindows()) {
            return preg_match(self::PLAIN_WINDOWS, $argument) === 1 ? $argument : self::quoteForCmd($argument);
        }

        if (preg_match(self::PLAIN_POSIX, $argument) === 1) {
            return $argument;
        }

        // Not escapeshellarg(): under a locale that is not UTF-8 it drops the
        // bytes of a multibyte name. Inside single quotes the shell reads
        // every byte literally; a single quote itself closes them, goes in
        // escaped, and opens them again.
        return "'" . str_replace("'", "'\\''", $argument) . "'";
    }

    /**
     * The argument between double quotes, for cmd.exe. Not escapeshellarg():
     * on Windows it replaces `%`, `!` and `"` with a space, and the tool gets
     * the name of another file.
     *
     * cmd.exe expands `%NAME%` inside quotes too, so each of those characters
     * leaves the quotes for a moment and goes in with a caret: `"100"^%".php"`.
     * It is what Symfony's Process does with its own arguments, and it reads
     * the same with and without delayed expansion (`cmd /V:ON`).
     */
    public static function quoteForCmd(string $argument): string
    {
        // A backslash right before the closing quote would escape it.
        $argument = (string) preg_replace('/(\\\\+)$/', '$1$1', $argument);

        return '"' . str_replace(['"', '^', '%', '!'], ['""', '"^^"', '"^%"', '"^!"'], $argument) . '"';
    }
}
