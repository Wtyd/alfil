<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\ToolOutputParser;

use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;

/**
 * Parses php-cs-fixer's GitLab report (`fix --dry-run --format=gitlab --diff`):
 * [{check_name: "PHP-CS-Fixer.<rule>", description, location: {path, lines: {begin, end}}}].
 * Without `--diff` the lines are 0; the issue then points at line 1.
 */
class PhpCsFixerOutputParser implements ToolOutputParserInterface
{
    use RelativizesFilePath;

    /** @return CodeIssue[] */
    public function parse(string $stdout, string $toolName): array
    {
        $data = json_decode(trim($stdout), true);
        if (!is_array($data)) {
            return [];
        }

        $issues = [];
        foreach ($data as $entry) {
            if (!is_array($entry) || !isset($entry['check_name'], $entry['location']['path'])) {
                continue;
            }
            $begin = (int) ($entry['location']['lines']['begin'] ?? 0);
            $end = (int) ($entry['location']['lines']['end'] ?? 0);
            $issues[] = new CodeIssue(
                $this->relativizePath((string) $entry['location']['path']),
                max(1, $begin),
                $end >= max(1, $begin) ? $end : null,
                null,
                (string) ($entry['description'] ?? $entry['check_name']),
                (string) preg_replace('/^PHP-CS-Fixer\./', '', (string) $entry['check_name']),
                'warning',
                $toolName
            );
        }
        return $issues;
    }
}
