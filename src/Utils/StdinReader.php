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
     * Everything on stdin, or an empty string when there is nothing to read:
     * stdin is a terminal (nothing was piped, and reading would leave the
     * command waiting for the user) or it cannot be read at all.
     */
    public function read(): string
    {
        $stdin = $this->stdin();
        if ($stdin === null || stream_isatty($stdin)) {
            return '';
        }

        // A stdin that cannot be read — a directory, a closed descriptor —
        // fails with a warning, which the application would turn into an
        // uncaught exception. It is read as empty: the caller already reports
        // an empty stdin.
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $contents = stream_get_contents($stdin);
        } finally {
            restore_error_handler();
        }

        return is_string($contents) ? $contents : '';
    }

    /**
     * @return resource|null the process' stdin, or null when it has none.
     */
    protected function stdin()
    {
        return defined('STDIN') ? STDIN : null;
    }
}
