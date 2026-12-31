<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Doubles\TestInAFolder;
use Tests\Utils\TestCase\UnitTestCase;
use Tests\Utils\Traits\FileSystemTrait;

/**
 * What is left of the folder of a test when the test ends. See factors.md.
 *
 * Each case runs a test of its own (TestInAFolder) in a folder of /tmp, so
 * nothing here touches `testsDir/failed/`, which is of the tests that fail
 * for real.
 *
 * @requires OS Linux|Darwin
 */
class FailedTestFolderTest extends UnitTestCase
{
    use FileSystemTrait;

    private const KEPT = 'failed/TestInAFolder-%s@work';

    private string $sandbox;

    /** @var string|false INFECTION as it was: Infection itself runs this test. */
    private $infection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = sys_get_temp_dir() . '/alfil-folder-' . uniqid('', true);
        mkdir($this->sandbox);

        $this->infection = getenv('INFECTION');
        putenv('INFECTION');
    }

    protected function tearDown(): void
    {
        putenv($this->infection === false ? 'INFECTION' : 'INFECTION=' . $this->infection);
        self::deleteDir($this->sandbox);

        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider endsOfATest
     *
     * @param int|string $dataName
     * @param int[]      $outcome  Failures, errors and skipped tests of the run.
     */
    public function the_folder_of_a_test_goes_and_only_the_one_of_a_failed_test_is_kept(
        string $method,
        $dataName,
        bool $underInfection,
        array $outcome,
        ?string $kept
    ): void {
        if ($underInfection) {
            putenv('INFECTION=1');
        }

        $result = (new TestInAFolder($method, $dataName, $this->sandbox . '/work'))->run();

        $this->assertSame($outcome, [$result->failureCount(), $result->errorCount(), $result->skippedCount()]);
        $this->assertSame($kept === null ? [] : $this->folderWithItsWitness($kept), $this->contentsOfTheSandbox());
    }

    /** @return array<string, array{string, int|string, bool, int[], ?string}> method, row, under Infection, outcome, folder kept */
    public function endsOfATest(): array
    {
        return [
            'passes'                      => ['passes', '', false, [0, 0, 0], null],
            'is skipped'                  => ['skips', '', false, [0, 0, 1], null],
            'fails an assertion'          => ['fails', '', false, [1, 0, 0], sprintf(self::KEPT, 'fails')],
            'throws'                      => ['throws', '', false, [0, 1, 0], sprintf(self::KEPT, 'throws')],
            'fails in a row of its own'   => ['fails', 'a row · "quoted"', false, [1, 0, 0], sprintf(self::KEPT, 'fails-a-row-quoted')],
            'fails under Infection'       => ['fails', '', true, [1, 0, 0], null],
            'throws under Infection'      => ['throws', '', true, [0, 1, 0], null],
        ];
    }

    /**
     * @test
     *
     * The folder kept has the name of the test, so a test that fails again
     * takes the place of what it left before. What other tests left stays.
     */
    public function a_test_that_fails_again_replaces_what_it_left_and_nothing_else(): void
    {
        $mine = $this->sandbox . '/' . sprintf(self::KEPT, 'fails');
        $another = $this->sandbox . '/failed/AnotherTest-it_failed@work';
        mkdir($mine, 0777, true);
        mkdir($another);
        file_put_contents($mine . '/of-the-last-time', '');
        file_put_contents($another . '/evidence', '');

        (new TestInAFolder('fails', '', $this->sandbox . '/work'))->run();

        $this->assertSame(
            array_merge(
                ['failed', 'failed/AnotherTest-it_failed@work', 'failed/AnotherTest-it_failed@work/evidence'],
                array_slice($this->folderWithItsWitness(sprintf(self::KEPT, 'fails')), 1)
            ),
            $this->contentsOfTheSandbox()
        );
    }

    /** @return string[] What TestInAFolder leaves in its folder, moved to $kept. */
    private function folderWithItsWitness(string $kept): array
    {
        return ['failed', $kept, $kept . '/src', $kept . '/vendor', $kept . '/witness'];
    }

    /** @return string[] Every directory and file of the sandbox, relative to it. */
    private function contentsOfTheSandbox(): array
    {
        $entries = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->sandbox, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            $entries[] = substr($entry->getPathname(), strlen($this->sandbox) + 1);
        }
        sort($entries);

        return $entries;
    }
}
