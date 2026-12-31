<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Utils\TestsPath;

/**
 * The folder of each PHPUnit process. See factors.md.
 */
class TestsPathTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider foldersOfAProcess
     *
     * Two processes with the same folder delete each other's files: the three
     * jobs of `ci-tests` differ in the group, the workers of ParaTest and the
     * threads of Infection in the slot. And the folder is deleted whole, so
     * whatever the command line says, it stays inside `testsDir/`.
     *
     * @param string[]     $argv
     * @param string|false $token
     */
    public function each_process_works_in_the_folder_of_its_group_and_its_slot(array $argv, $token, string $folder): void
    {
        $this->assertSame($folder, TestsPath::forProcess($argv, $token));
    }

    /** @return array<string, array{string[], string|false, string}> command line, TEST_TOKEN, folder */
    public function foldersOfAProcess(): array
    {
        return [
            'no group, no slot'                   => [['vendor/bin/phpunit'], false, 'testsDir/main'],
            'no command line at all'              => [[], false, 'testsDir/main'],
            'group as the next argument'          => [['phpunit', '--group', 'git', '--log-junit', 'junit.xml'], false, 'testsDir/git'],
            'group after an equals sign'          => [['phpunit', '--group=git', '--colors=always'], false, 'testsDir/git'],
            'several groups'                      => [['phpunit', '--group', 'release,git'], false, 'testsDir/release-git'],
            'group given twice: the last one'     => [['phpunit', '--group', 'git', '--group=release'], false, 'testsDir/release'],
            'only an excluded group'              => [['phpunit', '--exclude-group', 'git'], false, 'testsDir/main'],
            'excluded group after an equals sign' => [['phpunit', '--exclude-group=git'], false, 'testsDir/main'],
            'group and excluded group'            => [['phpunit', '--group', 'git', '--exclude-group', 'slow'], false, 'testsDir/git'],
            '--group with nothing after it'       => [['phpunit', '--group'], false, 'testsDir/main'],
            '--group= with nothing after it'      => [['phpunit', '--group='], false, 'testsDir/main'],
            'slot of one digit'                   => [['phpunit'], '1', 'testsDir/main-1'],
            'slot zero'                           => [['phpunit'], '0', 'testsDir/main-0'],
            'slot of two digits'                  => [['phpunit'], '10', 'testsDir/main-10'],
            'empty slot'                          => [['phpunit'], '', 'testsDir/main'],
            'group and slot'                      => [['phpunit', '--group', 'git'], '3', 'testsDir/git-3'],
            'group with spaces and symbols'       => [['phpunit', '--group', 'my group/v2.0'], false, 'testsDir/my-group-v2-0'],
            'group that points out of testsDir'   => [['phpunit', '--group=../../src'], false, 'testsDir/src'],
            'group that is only a way out'        => [['phpunit', '--group', '../..'], false, 'testsDir/main'],
            'slot that points out of testsDir'    => [['phpunit'], '../../src', 'testsDir/main-src'],
        ];
    }

    /**
     * @test
     * @dataProvider foldersOfFailedTests
     *
     * @param int|string $dataName
     */
    public function the_folder_of_a_failed_test_is_named_after_the_test_and_the_folder_it_ran_in(
        string $class,
        string $test,
        $dataName,
        string $path,
        string $kept
    ): void {
        $this->assertSame($kept, TestsPath::ofFailedTest($class, $test, $dataName, $path));
    }

    /** @return array<string, array{string, string, int|string, string, string}> class, method, row, folder it ran in, where it is kept */
    public function foldersOfFailedTests(): array
    {
        $class = 'Tests\System\Commands\AgentOptionTest';

        return [
            'a test without rows' => [
                $class, 'it_answers', '', 'testsDir/main',
                'testsDir/failed/AgentOptionTest-it_answers@main',
            ],
            'a row with a name' => [
                $class, 'it_answers', 'flows · gemini · stop', 'testsDir/main-3',
                'testsDir/failed/AgentOptionTest-it_answers-flows-gemini-stop@main-3',
            ],
            'the first row without a name' => [
                $class, 'it_answers', 0, 'testsDir/git',
                'testsDir/failed/AgentOptionTest-it_answers-0@git',
            ],
            'a class without a namespace' => [
                'LooseTest', 'it_answers', '', 'testsDir/main',
                'testsDir/failed/LooseTest-it_answers@main',
            ],
            'a row whose name points elsewhere' => [
                $class, 'it_answers', '../../../etc', 'testsDir/main',
                'testsDir/failed/AgentOptionTest-it_answers-etc@main',
            ],
            'a name longer than a directory entry' => [
                $class, str_repeat('a', 300), '', 'testsDir/main',
                'testsDir/failed/AgentOptionTest-' . str_repeat('a', 164) . '@main',
            ],
            'a folder anywhere else' => [
                $class, 'it_answers', '', '/tmp/sandbox/work',
                '/tmp/sandbox/failed/AgentOptionTest-it_answers@work',
            ],
        ];
    }
}
