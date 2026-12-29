<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Unit\Windows\WindowsSandbox;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ToolDetector;
use Wtyd\Alfil\Jobs\JobRegistry;

/** The tools `conf:init` offers. The tests of the command replace this class with ToolDetectorFake. */
class ToolDetectorTest extends UnitTestCase
{
    use WindowsSandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeSandbox('alfil-tools');
    }

    protected function tearDown(): void
    {
        $this->removeSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider vendorBins
     *
     * @param string[] $binaries
     * @param string[] $types
     */
    public function it_finds_the_tools_that_are_in_vendor_bin(array $binaries, array $types)
    {
        foreach ($binaries as $binary) {
            $this->write("vendor/bin/$binary", '');
        }

        $this->assertSame($types, (new ToolDetector(new JobRegistry()))->detect($this->sandbox . '/vendor/bin'));
    }

    /** @return array<string, array{string[], string[]}> */
    public function vendorBins(): array
    {
        $tools = [
            'phpstan', 'phpmd', 'phpcs', 'phpcbf', 'phpunit', 'paratest', 'pest', 'psalm', 'parallel-lint',
            'phpcpd', 'php-cs-fixer', 'pint', 'rector',
        ];

        return [
            'every tool'                 => [$tools, $tools],
            'some, next to other things' => [['pint', 'phpcs', 'composer', 'phpstan.phar'], ['phpcs', 'pint']],
            'no vendor/bin'              => [[], []],
        ];
    }
}
