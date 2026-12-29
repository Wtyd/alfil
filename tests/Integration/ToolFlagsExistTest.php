<?php

declare(strict_types=1);

namespace Tests\Integration;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\UnitTestCase;
use Tests\Utils\Traits\FileSystemTrait;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * The flags Alfil passes to each tool, against the help of the version there is
 * in vendor/. CI installs without a lock file: the version that drops a flag
 * turns its row red.
 *
 * Which key goes with which flag, and how the value is written, is for
 * JobBuildCommandTest. Not here: pest and pint, which are not in vendor/, and
 * phpcbf, which has the flags of phpcs but does not list them all.
 */
class ToolFlagsExistTest extends UnitTestCase
{
    use FileSystemTrait;

    /** @var string Rector writes its cache even to print its help. The one in /tmp belongs to whoever runs the tests. */
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/alfil-tools-' . uniqid('', true);
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        self::deleteDir($this->tmpDir);

        parent::tearDown();
    }

    /** @return array<string, array{string, string[], string[]}> type, arguments before `--help`, keys left out */
    public function tools(): array
    {
        return [
            // PHPStan has `clear-result-cache` as a command, not as a flag of `analyse`.
            'phpstan'       => ['phpstan', ['analyse'], ['clear-result-cache']],
            'phpcs'         => ['phpcs', [], []],
            'phpmd'         => ['phpmd', [], []],
            'phpunit'       => ['phpunit', [], []],
            'paratest'      => ['paratest', [], []],
            'psalm'         => ['psalm', [], []],
            'parallel-lint' => ['parallel-lint', [], []],
            // These two are of phpcpd-next, another package with the same binary.
            'phpcpd'        => ['phpcpd', [], ['acknowledged', 'preset']],
            'php-cs-fixer'  => ['php-cs-fixer', ['fix'], []],
            'rector'        => ['rector', ['process'], []],
        ];
    }

    /**
     * @test
     * @dataProvider tools
     *
     * @param string[] $arguments
     * @param string[] $leftOut
     */
    public function the_tool_has_every_flag_of_its_type(string $type, array $arguments, array $leftOut): void
    {
        $tool = "vendor/bin/$type";
        if (!is_file($tool)) {
            $this->markTestSkipped("There is no $tool.");
        }
        $flags = [];
        foreach ((new JobRegistry())->getArgumentMap($type) as $key => $spec) {
            if ($spec['type'] !== 'paths' && !in_array($key, $leftOut, true)) {
                $flags[$key] = $spec['flag'] ?? "--$key";
            }
        }

        $this->assertNotSame([], $flags);

        $help = $this->whatItPrints(array_merge([$tool], $arguments, ['--help']));
        $missing = array_filter($flags, static function (string $flag) use ($help): bool {
            return preg_match('/(?<![\w-])' . preg_quote($flag, '/') . '(?![\w-])/', $help) !== 1;
        });

        $this->assertSame([], $missing, $missing === [] ? '' : sprintf(
            "%s\nIts help does not list %s, which Alfil passes to it. It starts with:\n%s\n",
            trim($this->whatItPrints([$tool, '--version'])),
            implode(', ', $missing),
            substr(trim($help), 0, 300)
        ));
    }

    /**
     * With no terminal at either end, so its width is nothing to the tool, and
     * without the colors it may be asked for all the same.
     *
     * @param string[] $command
     */
    private function whatItPrints(array $command): string
    {
        $process = new Process(array_merge([PHP_BINARY], $command), null, ['TMPDIR' => $this->tmpDir]);
        $process->run();

        return (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput() . $process->getErrorOutput());
    }
}
