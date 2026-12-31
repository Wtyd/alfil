<?php

namespace Tests\Utils;

/**
 * The folder the tests of one PHPUnit process work in, under `testsDir/`.
 *
 * A checkout is shared by several processes at once: the jobs of the flow
 * `ci-tests`, the workers of ParaTest, the threads of Infection. Each wipes
 * its folder before and after every test, so each needs its own. Its name is
 * the group the process was asked for (`main` without one) and the slot
 * ParaTest and Infection hand their processes in TEST_TOKEN.
 */
final class TestsPath
{
    public const ROOT = 'testsDir';

    /** Where the folder of a test that failed is kept, next to the ones of the processes. */
    public const FAILED = 'failed';

    private const NO_GROUP = 'main';

    /** A longer name does not fit in a directory entry once the folder is appended. */
    private const TEST_NAME_LIMIT = 180;

    /**
     * @param string[]     $argv  The command line of PHPUnit.
     * @param string|false $token TEST_TOKEN as getenv() gives it.
     */
    public static function forProcess(array $argv, $token): string
    {
        $group = self::word(self::groupIn($argv));
        $slot = self::word((string) $token);

        return self::ROOT . '/' . ($group === '' ? self::NO_GROUP : $group) . ($slot === '' ? '' : '-' . $slot);
    }

    /**
     * @param string     $class    The class of the test.
     * @param string     $test     Its method.
     * @param int|string $dataName The row of its data provider, '' without one.
     * @param string     $path     The folder it ran in.
     */
    public static function ofFailedTest(string $class, string $test, $dataName, string $path): string
    {
        $shortClass = substr((string) strrchr('\\' . $class, '\\'), 1);
        $name = self::word($shortClass . '-' . $test . ((string) $dataName === '' ? '' : '-' . $dataName));

        return dirname($path) . '/' . self::FAILED . '/' . substr($name, 0, self::TEST_NAME_LIMIT) . '@' . basename($path);
    }

    /**
     * The value of `--group`, in either of the ways PHPUnit reads it. Given
     * twice, the last one counts, as it does for PHPUnit.
     *
     * @param string[] $argv
     */
    private static function groupIn(array $argv): string
    {
        $group = '';
        foreach ($argv as $position => $argument) {
            if ($argument === '--group') {
                $group = (string) ($argv[$position + 1] ?? '');
            } elseif (strpos($argument, '--group=') === 0) {
                $group = substr($argument, strlen('--group='));
            }
        }

        return $group;
    }

    /**
     * The folder is deleted whole, and part of its name comes from outside:
     * nothing that could lead out of `testsDir/` stays in it.
     */
    private static function word(string $text): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_]+/', '-', $text), '-');
    }
}
