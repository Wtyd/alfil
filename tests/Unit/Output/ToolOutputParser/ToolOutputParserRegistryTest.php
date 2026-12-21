<?php

declare(strict_types=1);

namespace Tests\Unit\Output\ToolOutputParser;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\ToolOutputParser\PhpcsOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PhpmdOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PhpstanOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PsalmOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\ParallelLintOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PhpcpdOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PhpCsFixerOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\PintOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\RectorOutputParser;
use Wtyd\Alfil\Output\ToolOutputParser\ToolOutputParserRegistry;

class ToolOutputParserRegistryTest extends UnitTestCase
{
    private ToolOutputParserRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ToolOutputParserRegistry();
    }

    /** @test */
    function it_returns_correct_parser_for_each_supported_type()
    {
        $this->assertInstanceOf(PhpstanOutputParser::class, $this->registry->getParser('phpstan'));
        $this->assertInstanceOf(PhpcsOutputParser::class, $this->registry->getParser('phpcs'));
        $this->assertInstanceOf(PsalmOutputParser::class, $this->registry->getParser('psalm'));
        $this->assertInstanceOf(PhpmdOutputParser::class, $this->registry->getParser('phpmd'));
        $this->assertInstanceOf(ParallelLintOutputParser::class, $this->registry->getParser('parallel-lint'));
        $this->assertInstanceOf(PhpcpdOutputParser::class, $this->registry->getParser('phpcpd'));
        $this->assertInstanceOf(PhpCsFixerOutputParser::class, $this->registry->getParser('php-cs-fixer'));
        $this->assertInstanceOf(PintOutputParser::class, $this->registry->getParser('pint'));
        $this->assertInstanceOf(RectorOutputParser::class, $this->registry->getParser('rector'));
    }

    /** @test */
    function it_returns_null_for_unsupported_types()
    {
        $this->assertNull($this->registry->getParser('phpunit'));
        $this->assertNull($this->registry->getParser('phpcbf'));
        $this->assertNull($this->registry->getParser('pest'));
        $this->assertNull($this->registry->getParser('commit-msg'));
        $this->assertNull($this->registry->getParser('script'));
        $this->assertNull($this->registry->getParser('custom'));
        $this->assertNull($this->registry->getParser('nonexistent'));
    }

    /** @test */
    function has_parser_returns_correct_boolean()
    {
        $this->assertTrue($this->registry->hasParser('phpstan'));
        $this->assertTrue($this->registry->hasParser('phpcs'));
        $this->assertFalse($this->registry->hasParser('phpunit'));
        $this->assertFalse($this->registry->hasParser('nonexistent'));
    }
}
