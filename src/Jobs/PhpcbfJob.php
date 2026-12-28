<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Jobs;

class PhpcbfJob extends PhpcsJob
{
    public function supportsStructuredOutput(): bool
    {
        return false;
    }

    public function applyStructuredOutputFormat(): bool
    {
        return false;
    }

    public static function getDefaultExecutable(): string
    {
        return 'phpcbf';
    }

    public function mayApplyFixes(): bool
    {
        return true;
    }

    /**
     * The cbf report, which phpcbf always prints, marks a file whose fixable
     * errors are still there after the run.
     */
    private const FAILED_TO_FIX = 'FAILED TO FIX';

    /**
     * The exit code of phpcbf changed meaning in PHPCS 4. PHPCS 3: 0 nothing
     * fixed, 1 fixed, 2 failed to fix. PHPCS 4, a bitmask of what is left: 1
     * fixable, 2 non-fixable, 4 failed to fix. So 2 is a failure in the first
     * and "only what it cannot fix is left" in the second. The report tells
     * them apart: the fixer did its job unless a file is FAILED TO FIX. What
     * it cannot fix is phpcs's to report, as it always was with PHPCS 3.
     *
     * Both codes also come from what had to launch it: `make` ends with 2 when
     * there is no phpcbf, `docker exec` with 1 when the container is stopped.
     * Output without a report means that phpcbf did not run. With no output at
     * all, there is only the exit code, read as in PHPCS 3.
     */
    public function isSuccessfulExit(int $exitCode, string $output): bool
    {
        if ($exitCode === 0 || $output === '') {
            return in_array($exitCode, [0, 1], true);
        }

        return in_array($exitCode, [1, 2], true)
            && preg_match('/PHPCBF RESULT SUMMARY|No fixable errors were found/', $output) === 1
            && strpos($output, self::FAILED_TO_FIX) === false;
    }

    /**
     * Both versions sum up what they fixed (`A TOTAL OF 4 ERRORS WERE FIXED IN
     * 1 FILE`), whatever the exit code. Without output, exit 1 is "fixed", as in
     * PHPCS 3.
     */
    public function isFixApplied(int $exitCode, string $output = ''): bool
    {
        return $output === ''
            ? $exitCode === 1
            : preg_match('/A TOTAL OF [1-9]\d* ERRORS? WERE FIXED/', $output) === 1;
    }
}
