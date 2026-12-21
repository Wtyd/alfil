<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

/** Real tool outputs saved with the project root as `__CWD__`. */
trait FixtureOutput
{
    private function fixture(string $path): string
    {
        $content = (string) file_get_contents(getcwd() . "/tests/fixtures/tool-outputs/$path");

        return str_replace('__CWD__', (string) getcwd(), $content);
    }
}
