<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Utils;

/**
 * Reads what was piped to the process. A class of its own so the commands can
 * be run in tests with a stand-in for stdin.
 */
class StdinReader
{
    /**
     * Everything on stdin, or an empty string when stdin is a terminal: nothing
     * was piped, and reading would leave the command waiting for the user.
     */
    public function read(): string
    {
        if (!defined('STDIN') || stream_isatty(STDIN)) {
            return '';
        }

        return (string) stream_get_contents(STDIN);
    }
}
