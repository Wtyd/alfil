<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\InputFilesPerJob;

class InputFilesPerJobTest extends UnitTestCase
{
    /**
     * @test
     * The array is the `inputFiles` block of a job in the JSON output: the
     * files that matched as a list, how many they are, and how many there were
     * before the paths of the job filtered them.
     */
    public function to_array_carries_the_matched_files_their_count_and_the_total(): void
    {
        $perJob = new InputFilesPerJob([3 => 'src/A.php', 7 => 'src/B.php'], 5);

        $this->assertSame(
            [
                'matched'        => ['src/A.php', 'src/B.php'],
                'matchedCount'   => 2,
                'totalAvailable' => 5,
            ],
            $perJob->toArray()
        );
    }
}
