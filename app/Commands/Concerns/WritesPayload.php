<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands\Concerns;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Puts a `--format=json` payload on stdout as the bytes that were built.
 *
 * Raw, because a payload is data and not a console message: a command, a path
 * or an error text can read like markup (`<info>`) or carry an escaped bracket
 * (`grep '\<TODO\>'`), and the console formatter would drop the tags and the
 * backslash — inside a JSON string, an illegal escape. At quiet verbosity,
 * because `-q` silences messages and the payload is what the command was run
 * for.
 */
trait WritesPayload
{
    /**
     * @SuppressWarnings(PHPMD.UnusedPrivateMethod) used by classes that consume the trait
     */
    private function writePayload(string $payload): void
    {
        $this->output->writeln($payload, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }
}
