<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Hooks\HooksDirectory;

/**
 * Which directory the hooks live in (tests/Unit/Hooks/factors-githooks-entries.md,
 * table «4.1 · two locations»): `.alfil/hooks` since 4.1, `.githooks` for an
 * installation made before, which keeps being used until it is moved.
 */
class HooksDirectoryTest extends UnitTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/alfil-hooks-directory-' . uniqid();
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    /**
     * @test
     * @dataProvider states
     *
     * @param string[] $current what `.alfil/hooks` is or holds
     * @param string[] $legacy what `.githooks` is or holds
     */
    public function it_resolves_the_directory_in_use(array $current, array $legacy, string $inUse, bool $isLegacy, bool $hasLeftover): void
    {
        $this->arrange('.alfil/hooks', $current);
        $this->arrange('.githooks', $legacy);

        $directory = new HooksDirectory($this->root);

        $this->assertSame(
            ['inUse' => $inUse, 'legacy' => $isLegacy, 'leftover' => $hasLeftover],
            ['inUse' => $directory->inUse(), 'legacy' => $directory->isLegacy(), 'leftover' => $directory->hasLeftover()]
        );
    }

    /**
     * @return array<string, array{string[], string[], string, bool, bool}>
     */
    public function states(): array
    {
        $new = HooksDirectory::CURRENT;
        $old = HooksDirectory::LEGACY;

        return [
            // Nothing installed before: the new directory.
            'neither exists'                          => [[], [], $new, false, false],
            '.githooks is empty'                      => [[], ['dir'], $new, false, false],
            '.githooks holds only the run history'    => [[], ['dir', 'history/run.json'], $new, false, false],
            '.githooks holds only a subdirectory'     => [[], ['dir', 'docs/'], $new, false, false],
            '.githooks holds only a dotfile'          => [[], ['dir', '.gitkeep'], $new, false, false],
            '.githooks holds a file that is no hook'  => [[], ['dir', 'README.md', 'common.sh'], $new, false, false],
            'a directory named after an event'        => [[], ['dir', 'pre-commit/'], $new, false, false],
            '.githooks is a regular file'             => [[], ['file'], $new, false, false],

            // An installation made before 4.1: it stays where it is.
            '.githooks holds a hook'                  => [[], ['dir', 'pre-commit'], $old, true, false],
            '.githooks holds a hook and the history'  => [[], ['dir', 'pre-push', 'history/run.json'], $old, true, false],
            'a hook beside files that are not hooks'  => [[], ['dir', 'README.md', 'commit-msg'], $old, true, false],
            '.alfil exists, without its hooks'        => [['parent-only'], ['dir', 'pre-commit'], $old, true, false],
            '.alfil/hooks is a regular file'          => [['file'], ['dir', 'pre-commit'], $old, true, false],

            // The new directory exists: it wins, and what stays in .githooks is a leftover.
            '.alfil/hooks is empty'                   => [['dir'], [], $new, false, false],
            '.alfil/hooks holds a hook'               => [['dir', 'pre-commit'], [], $new, false, false],
            'empty .alfil/hooks, hooks in .githooks'  => [['dir'], ['dir', 'pre-commit'], $new, false, true],
            'hooks in both'                           => [['dir', 'pre-commit'], ['dir', 'pre-commit', 'pre-push'], $new, false, true],
            'hooks in .alfil, history in .githooks'   => [['dir', 'pre-commit'], ['dir', 'history/run.json'], $new, false, false],
        ];
    }

    /** @test */
    public function it_lists_the_hook_scripts_of_a_directory_and_nothing_else(): void
    {
        $this->arrange('.githooks', ['dir', 'pre-push', 'pre-commit', 'README.md', '.gitkeep', 'history/run.json', 'commit-msg/']);

        $this->assertSame(['pre-commit', 'pre-push'], (new HooksDirectory($this->root))->hooksIn(HooksDirectory::LEGACY));
    }

    /** @test */
    public function it_gives_the_absolute_path_of_a_directory(): void
    {
        $this->assertSame(
            $this->root . DIRECTORY_SEPARATOR . '.alfil' . DIRECTORY_SEPARATOR . 'hooks',
            (new HooksDirectory($this->root))->path(HooksDirectory::CURRENT)
        );
    }

    /**
     * @test
     * `alfil hook` and `alfil status` print this sentence, and their tests
     * build the expected text with the same method, so nothing else pins what
     * it says.
     */
    public function the_leftover_notice_names_the_ignored_directory_before_the_one_in_use(): void
    {
        $this->assertSame(
            "'.githooks' still holds hook scripts that are no longer run: '.alfil/hooks' takes precedence. Remove them.",
            HooksDirectory::leftoverNotice()
        );
    }

    /**
     * @test
     * The same goes for this one: outside the tests of the release, nothing
     * else spells it out.
     */
    public function the_deprecation_notice_ends_with_the_directory_the_hooks_move_to(): void
    {
        $this->assertSame(
            "'.githooks' is deprecated and will no longer be used in 5.0: run 'alfil hook:clean' "
                . "and then 'alfil hook' to move the hooks to '.alfil/hooks'.",
            HooksDirectory::deprecationNotice()
        );
    }

    /**
     * `dir` makes the directory, `file` a regular file in its place,
     * `parent-only` only its parent; any other entry is created inside it — a
     * directory when it ends in a slash, a file under its parents otherwise.
     *
     * @param string[] $spec
     */
    private function arrange(string $relative, array $spec): void
    {
        $path = "$this->root/$relative";
        foreach ($spec as $entry) {
            if ($entry === 'dir') {
                mkdir($path, 0755, true);
            } elseif ($entry === 'parent-only') {
                mkdir(dirname($path), 0755, true);
            } elseif ($entry === 'file') {
                @mkdir(dirname($path), 0755, true);
                file_put_contents($path, 'not a directory');
            } elseif (substr($entry, -1) === '/') {
                mkdir("$path/$entry", 0755, true);
            } else {
                @mkdir(dirname("$path/$entry"), 0755, true);
                file_put_contents("$path/$entry", "#!/bin/sh\n");
            }
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->remove("$path/$entry");
            }
            rmdir($path);
            return;
        }
        @unlink($path);
    }
}
