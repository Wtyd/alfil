<?php

declare(strict_types=1);

namespace Tests\System\Docs;

use Tests\Utils\TestCase\SystemTestCase;

/**
 * The configurations a newcomer copies: the ones of the home page and of the
 * migration guides.
 */
class DocConfigTest extends SystemTestCase
{
    /**
     * A key that Alfil does not know is only a warning, so an exit 0 would not
     * tell that a page has fallen behind.
     *
     * @test
     * @dataProvider configurations
     */
    public function a_configuration_of_the_docs_passes_conf_check_as_it_is(string $config): void
    {
        file_put_contents($this->path . '/alfil.php', $config);

        ob_start();
        $exit = $this->artisan('conf:check --format=json')->run();
        $payload = json_decode((string) ob_get_clean(), true);

        // How to size a flow is advice for each project, not a fault of the sample.
        $sizing = "/exceeds the flow's processes|with no 'memory-budget'/";
        $this->assertSame(
            ['errors' => [], 'warnings' => [], 'deprecations' => []],
            [
                'errors'       => $payload['errors'],
                'warnings'     => preg_grep($sizing, $payload['warnings'], PREG_GREP_INVERT),
                'deprecations' => $payload['deprecations'],
            ]
        );
        $this->assertSame(0, $exit);
    }

    /**
     * They are found by their shape: a page that writes its own in another way
     * would drop out of the test above, and with none left PHPUnit skips it.
     *
     * @test
     */
    public function the_pages_that_have_a_configuration_are_the_ones_checked(): void
    {
        $pages = array_map(static function (string $name): string {
            return explode(':', $name)[0];
        }, array_keys($this->configurations()));

        $this->assertSame([
            'docs/index.md',
            'docs/migration/from-captainhook.md',
            'docs/migration/from-grumphp.md',
            'docs/migration/v2-to-v3.md',
        ], array_values(array_unique($pages)));
    }

    /**
     * Every `php` block with a `return [`, under the page and the line its
     * fence is on.
     *
     * @return array<string, array{string}>
     */
    public function configurations(): array
    {
        $root = dirname(__DIR__, 3);
        $configurations = [];
        foreach (array_merge(["$root/docs/index.md"], glob("$root/docs/migration/*.md") ?: []) as $page) {
            $text = (string) file_get_contents($page);
            preg_match_all('/^ *```php\b[^\n]*\n(.*?)^ *```/ms', $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($blocks as [[, $offset], [$config]]) {
                if (strpos($config, 'return [') !== false) {
                    $line = substr_count($text, "\n", 0, $offset) + 1;
                    $configurations[substr($page, strlen("$root/")) . ":$line"] = [$config];
                }
            }
        }

        return $configurations;
    }
}
