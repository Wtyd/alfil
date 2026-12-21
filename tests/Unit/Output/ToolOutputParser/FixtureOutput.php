<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

/** Real tool outputs saved with the project root as `__CWD__`. */
trait FixtureOutput
{
    private function fixture(string $path): string
    {
        $content = (string) file_get_contents(getcwd() . "/tests/fixtures/tool-outputs/$path");

        // With `/` on Windows too: a `\` would be an escape inside the JSON fixtures.
        return str_replace('__CWD__', str_replace('\\', '/', (string) getcwd()), $content);
    }
}
