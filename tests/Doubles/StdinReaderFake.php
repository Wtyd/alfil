<?php

declare(strict_types=1);

namespace Tests\Doubles;

use Wtyd\Alfil\Utils\StdinReader;

/**
 * Stands in for the process' stdin: returns the text it was built with and
 * counts the reads, so a test can assert that stdin was never touched.
 */
class StdinReaderFake extends StdinReader
{
    public int $reads = 0;

    private string $contents;

    public function __construct(string $contents = '')
    {
        $this->contents = $contents;
    }

    public function read(): string
    {
        $this->reads++;

        return $this->contents;
    }
}
