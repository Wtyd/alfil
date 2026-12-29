<?php

declare(strict_types=1);

namespace Tests\System\Commands\FlowCommand;

use Tests\Utils\TestCase\SystemTestCase;

/**
 * FEAT-13 wiring of `--fast-dirty` on `flow`:
 *  - mutual exclusion of the set-defining flags (`--fast-dirty`, `--fast`,
 *    `--fast-branch`, `--files`, `--files-from`), two by two.
 *
 * Each set-defining flag picks a different file set; combining two has no
 * semantics and must abort with exit code 1.
 *
 * These tests run via `$this->artisan(...)`: they do NOT invoke git so they
 * stay outside `@group git`. The set-computation lives in
 * FileUtilsWorktreeDiffTest.
 */
class FastDirtyTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'true',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();
    }

    /**
     * @test
     * @dataProvider flagsThatExcludeEachOther
     */
    public function exits_with_error_when_two_flags_pick_the_files(string $flags, string $named): void
    {
        $this->artisan("flow qa $flags --config=$this->configPath")
            ->expectsOutput("$named are mutually exclusive")
            ->notContainsStringInOutput('lint_src')
            ->assertExitCode(1);
    }

    /**
     * Typed backwards: the message has an order of its own.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function flagsThatExcludeEachOther(): array
    {
        return [
            'fast-dirty × fast'        => ['--fast --fast-dirty', '--fast-dirty and --fast'],
            'fast-dirty × fast-branch' => ['--fast-branch --fast-dirty', '--fast-dirty and --fast-branch'],
            'fast-dirty × files'       => ['--files=a.php --fast-dirty', '--fast-dirty and --files'],
            'fast-dirty × files-from'  => ['--files-from=list.txt --fast-dirty', '--fast-dirty and --files-from'],
            'fast × fast-branch'       => ['--fast-branch --fast', '--fast and --fast-branch'],
            'fast × files'             => ['--files=a.php --fast', '--fast and --files'],
            'fast × files-from'        => ['--files-from=list.txt --fast', '--fast and --files-from'],
            'fast-branch × files'      => ['--files=a.php --fast-branch', '--fast-branch and --files'],
            'fast-branch × files-from' => ['--files-from=list.txt --fast-branch', '--fast-branch and --files-from'],
            'files × files-from'       => ['--files-from=list.txt --files=a.php', '--files and --files-from'],
        ];
    }
}
