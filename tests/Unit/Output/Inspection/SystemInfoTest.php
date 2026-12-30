<?php

declare(strict_types=1);

namespace Tests\Unit\Output\Inspection;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\Inspection\SystemInfo;

/**
 * Factor table B (see factors.md): SystemInfo::status() classifies the relation
 * between `processes` and `cpus`. The pathogenic class is `processes == cpus`
 * (a `>` → `>=` mutant would mislabel it as a warning).
 */
class SystemInfoTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider statusCases
     */
    public function status_classifies_processes_against_cpus(int $cpus, ?int $processes, string $expected)
    {
        $info = new SystemInfo($cpus, $processes);

        $this->assertSame($expected, $info->status());
    }

    public function statusCases(): array
    {
        return [
            // cpus, processes, expected status
            'no config (processes null)'                  => [8, null, SystemInfo::STATUS_NO_CONFIG],
            'processes > cpus (over-subscription)'        => [4, 5, SystemInfo::STATUS_WARNING],
            'processes == cpus (boundary, fits → ok)'     => [4, 4, SystemInfo::STATUS_OK],
            'processes == cpus + 1 (boundary, warning)'   => [4, 5, SystemInfo::STATUS_WARNING],
            'processes == 1 (under-utilising → tip)'      => [4, 1, SystemInfo::STATUS_TIP],
            'processes == 1 and cpus == 1 (tip)'          => [1, 1, SystemInfo::STATUS_TIP],
            '2 <= processes < cpus (fits → ok)'           => [8, 2, SystemInfo::STATUS_OK],
        ];
    }

    /**
     * Table B2: processes × largest job against the available memory, which
     * may be unknown on either side.
     *
     * @test
     * @dataProvider memoryCases
     */
    public function memory_turns_a_fitting_number_of_processes_into_a_warning(
        ?int $available,
        ?int $largestJob,
        string $expected,
        ?int $perProcess
    ) {
        $info = new SystemInfo(32, 6, ['availableMb' => $available, 'totalMb' => 16000], $largestJob);

        $this->assertSame($expected, $info->status());
        $this->assertSame($perProcess, $info->getPerProcessMb());
    }

    public function memoryCases(): array
    {
        return [
            'they do not fit'                 => [10000, 1700, SystemInfo::STATUS_WARNING, 1666],
            'exactly the memory available'    => [10200, 1700, SystemInfo::STATUS_OK, 1700],
            'one MB more than available'      => [10199, 1700, SystemInfo::STATUS_WARNING, 1699],
            'no history'                      => [10000, null, SystemInfo::STATUS_OK, 1666],
            'memory unknown (Windows)'        => [null, 1700, SystemInfo::STATUS_OK, null],
        ];
    }

    /** @test The CPUs are said first: they are the cheaper thing to fix. */
    public function the_cpus_come_before_the_memory()
    {
        $info = new SystemInfo(4, 6, ['availableMb' => 100, 'totalMb' => 200], 1700);

        $this->assertStringContainsString('exceeds available CPUs', (string) $info->warning());
    }

    /** @test As many processes as CPUs is not too many: what is said then is the memory. */
    public function with_as_many_processes_as_cpus_the_warning_is_the_one_of_the_memory()
    {
        $info = new SystemInfo(8, 8, ['availableMb' => 1000, 'totalMb' => 2000], 1700);

        $this->assertSame(
            "'processes' (8) times the memory of the largest job (1700 MB) exceeds"
            . " the available memory (1000 MB). Declare a 'memory-budget'.",
            $info->warning()
        );
    }

    /**
     * @test
     * @dataProvider warningPresenceCases
     */
    public function warning_is_present_only_on_over_subscription(int $cpus, ?int $processes, bool $hasWarning)
    {
        $info = new SystemInfo($cpus, $processes);

        $this->assertSame($hasWarning, $info->warning() !== null);
    }

    public function warningPresenceCases(): array
    {
        return [
            'no config → no warning'              => [8, null, false],
            'within budget (ok) → no warning'     => [8, 2, false],
            'boundary (processes == cpus) → none' => [4, 4, false],
            'tip → no warning'                    => [4, 1, false],
            'over-subscription → warning'         => [4, 5, true],
        ];
    }

    /** @test */
    public function warning_message_is_exact()
    {
        $info = new SystemInfo(4, 9);

        $this->assertSame(
            "'processes' (9) exceeds available CPUs (4). This may saturate the machine.",
            $info->warning()
        );
    }

    /** @test */
    public function getters_return_constructor_values()
    {
        $info = new SystemInfo(12, 6);

        $this->assertSame(12, $info->getCpus());
        $this->assertSame(6, $info->getProcesses());
    }
}
