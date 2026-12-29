<?php

declare(strict_types=1);

namespace Tests\System\Commands\JobCommand;

use Tests\Utils\TestCase\SystemTestCase;

/**
 * FEAT-13 wiring of `--fast-dirty` on `job`. Same contract as the FlowCommand
 * counterpart: combining set-defining flags is illegal and aborts with exit 1.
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
     * @dataProvider \Tests\System\Commands\FlowCommand\FastDirtyTest::flagsThatExcludeEachOther
     */
    public function exits_with_error_when_two_flags_pick_the_files(string $flags, string $named): void
    {
        $this->artisan("job lint_src $flags --config=$this->configPath")
            ->expectsOutput("$named are mutually exclusive")
            ->notContainsStringInOutput('lint_src')
            ->assertExitCode(1);
    }
}
