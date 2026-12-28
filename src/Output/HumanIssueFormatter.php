<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\ToolOutputParser\ToolOutputParserRegistry;

/**
 * Renders a tool's raw JSON output as a human-readable text block consumable
 * by a CI section reader. Null for jobs without a registered parser, broken
 * JSON, or any case where no issues are parsed: the caller must then show the
 * original tool output, for the operator always has to see why a job is KO.
 *
 * Drives BUG-18: structured formats (codeclimate, sarif) reconfigure the
 * tools to emit JSON for the file-based formatters, and that JSON used to
 * leak into the KO section as the visible body.
 */
final class HumanIssueFormatter
{
    use RelativizesFilePath;

    /** A row of the listing: the line and the message. Its file is the last line against the margin. */
    public const ISSUE_ROW = '/^  line (\d+)(?::\d+)?  (.+)$/';

    private ToolOutputParserRegistry $registry;

    public function __construct(ToolOutputParserRegistry $registry)
    {
        $this->registry = $registry;
    }

    public function format(string $jobType, string $stdout): ?string
    {
        $parser = $this->registry->getParser($jobType);
        $issues = $parser === null ? [] : $parser->parse($stdout, $jobType);

        return count($issues) === 0 ? null : $this->renderIssues($issues);
    }

    /**
     * @param CodeIssue[] $issues
     */
    private function renderIssues(array $issues): string
    {
        /** @var array<string, CodeIssue[]> $byFile */
        $byFile = [];
        foreach ($issues as $issue) {
            $file = $this->relativizePath($issue->getFile());
            if (!isset($byFile[$file])) {
                $byFile[$file] = [];
            }
            $byFile[$file][] = $issue;
        }

        $lines = [];
        foreach ($byFile as $file => $fileIssues) {
            $lines[] = $file;
            foreach ($fileIssues as $issue) {
                $location = 'line ' . $issue->getLine();
                $column = $issue->getColumn();
                if ($column !== null) {
                    $location .= ':' . $column;
                }
                $message = str_replace("\n", "\n    ", $issue->getMessage());
                $lines[] = '  ' . $location . '  ' . $message . '  [' . $issue->getRuleId() . ']';
            }
            $lines[] = '';
        }

        $fileCount = count($byFile);
        $issueCount = count($issues);
        $lines[] = sprintf(
            'Totals: %d %s, %d %s',
            $fileCount,
            $fileCount === 1 ? 'file' : 'files',
            $issueCount,
            $issueCount === 1 ? 'issue' : 'issues'
        );

        return implode("\n", $lines) . "\n";
    }
}
