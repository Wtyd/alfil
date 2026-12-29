<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

/**
 * Reads the examples of `docs/` as they are written: what a test runs is what
 * a reader copies.
 */
trait DocExampleTrait
{
    /** The first code block after a text that the page has only once. */
    protected function docExample(string $page, string $after): string
    {
        $text = (string) file_get_contents(dirname(__DIR__, 3) . "/docs/$page");
        $this->assertSame(1, substr_count($text, $after), "docs/$page must say once \"$after\", which is how its example is found.");

        $found = preg_match('/^```\w*\n(.*?)^```$/ms', $text, $block, 0, (int) strpos($text, $after));
        $this->assertSame(1, $found, "docs/$page has no example after \"$after\".");

        return $block[1];
    }

    /**
     * An example that is only some keys of the configuration, as an array, for
     * the builder to put the rest.
     * @return array<string, mixed>
     */
    protected function docFragment(string $example): array
    {
        return eval("return [\n$example];");
    }
}
