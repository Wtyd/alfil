<?php

declare(strict_types=1);

namespace Tests\Unit\Output\Inspection;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\Inspection\SystemInfo;
use Wtyd\Alfil\Output\Inspection\SystemInfoJsonFormatter;

class SystemInfoJsonFormatterTest extends UnitTestCase
{
    /** @test */
    public function it_serialises_within_budget_with_null_warning()
    {
        $json = (new SystemInfoJsonFormatter())->format(new SystemInfo(8, 4));

        $this->assertSame(
            ['version' => 2, 'cpus' => 8, 'processes' => 4, 'memory' => ['totalMb' => null, 'availableMb' => null, 'perProcessMb' => null, 'largestJobMb' => null], 'warning' => null],
            json_decode($json, true)
        );
    }

    /**
     * `json_decode` throws away the formatting, so a decoded assertion cannot
     * see the encoding flags at all. The payload is meant to be readable in a
     * terminal, which is what JSON_PRETTY_PRINT is there for — pin the bytes.
     *
     * @test
     */
    public function it_serialises_as_pretty_printed_json()
    {
        $json = (new SystemInfoJsonFormatter())->format(new SystemInfo(8, 4));

        $this->assertSame(
            "{\n"
            . "    \"version\": 2,\n"
            . "    \"cpus\": 8,\n"
            . "    \"processes\": 4,\n"
            . "    \"memory\": {\n"
            . "        \"totalMb\": null,\n"
            . "        \"availableMb\": null,\n"
            . "        \"perProcessMb\": null,\n"
            . "        \"largestJobMb\": null\n"
            . "    },\n"
            . "    \"warning\": null\n"
            . '}',
            $json
        );
    }

    /** @test */
    public function it_serialises_over_subscription_with_warning_message()
    {
        $json = (new SystemInfoJsonFormatter())->format(new SystemInfo(4, 9));

        $this->assertSame(
            [
                'version' => 2,
                'cpus' => 4,
                'processes' => 9,
                'memory' => ['totalMb' => null, 'availableMb' => null, 'perProcessMb' => null, 'largestJobMb' => null],
                'warning' => "'processes' (9) exceeds available CPUs (4). This may saturate the machine.",
            ],
            json_decode($json, true)
        );
    }

    /** @test */
    public function it_serialises_the_memory_and_the_warning_it_leads_to()
    {
        $memory = ['availableMb' => 10000, 'totalMb' => 12000];
        $json = (new SystemInfoJsonFormatter())->format(new SystemInfo(32, 6, $memory, 1700));

        $this->assertSame(
            [
                'version' => 2,
                'cpus' => 32,
                'processes' => 6,
                'memory' => ['totalMb' => 12000, 'availableMb' => 10000, 'perProcessMb' => 1666, 'largestJobMb' => 1700],
                'warning' => "'processes' (6) times the memory of the largest job (1700 MB) exceeds the available"
                    . " memory (10000 MB). Declare a 'memory-budget'.",
            ],
            json_decode($json, true)
        );
    }

    /** @test */
    public function it_serialises_no_config_with_null_processes_and_warning()
    {
        $json = (new SystemInfoJsonFormatter())->format(new SystemInfo(8, null));

        $this->assertSame(
            ['version' => 2, 'cpus' => 8, 'processes' => null, 'memory' => ['totalMb' => null, 'availableMb' => null, 'perProcessMb' => null, 'largestJobMb' => null], 'warning' => null],
            json_decode($json, true)
        );
    }
}
