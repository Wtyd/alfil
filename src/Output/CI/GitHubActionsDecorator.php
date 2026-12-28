<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\CI;

use Wtyd\Alfil\Output\HumanIssueFormatter;

/**
 * GitHub Actions CI decorator.
 *
 * Wraps job execution in ::group/::endgroup for collapsible sections.
 * Parses error output for file:line patterns and emits ::error annotations
 * that appear inline in the PR diff.
 */
class GitHubActionsDecorator extends CIOutputDecorator
{
    public function onJobStart(string $jobName): void
    {
        echo "::group::$jobName\n";
        $this->inner->onJobStart($jobName);
    }

    public function onJobSuccess(string $jobName, string $time): void
    {
        $this->inner->onJobSuccess($jobName, $time);
        echo "::endgroup::\n";
    }

    public function onJobError(string $jobName, string $time, string $output): void
    {
        $this->emitErrorAnnotations($output);
        $this->inner->onJobError($jobName, $time, $output);
        echo "::endgroup::\n";
    }

    /**
     * Parse tool output for file:line patterns and emit GitHub Actions error annotations.
     * In the listing of HumanIssueFormatter the file goes above the rows of its issues.
     *
     * @SuppressWarnings(PHPMD.UndefinedVariable) preg_match assigns $matches by reference
     */
    private function emitErrorAnnotations(string $output): void
    {
        $lines = explode("\n", $output);
        $listedFile = '';

        foreach ($lines as $line) {
            $matches = [];
            if ($listedFile !== '' && preg_match(HumanIssueFormatter::ISSUE_ROW, $line, $matches)) {
                echo "::error file=$listedFile,line=$matches[1]::$matches[2]\n";
                continue;
            }
            if (preg_match('/^\S/', $line)) {
                $listedFile = $line;
            }
            // Match patterns like "file.php:42" or "file.php on line 42"
            if (preg_match('/(?:^|\s)([^\s:]+\.php)(?::|\ on\ line\ )(\d+)/', $line, $matches)) {
                $message = trim($line);

                echo "::error file=$matches[1],line=$matches[2]::$message\n";
            }
        }
    }
}
