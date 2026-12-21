<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\ToolOutputParser;

use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\ToolOutputParser\Concerns\ExtractsJsonDocument;

/**
 * Parses Rector's JSON report (`process --dry-run --output-format=json`).
 * One issue per pending change (`file_diffs[].changes[]`, rule and line) and
 * one error per file Rector could not process (`errors[]`), which is what
 * makes the job fail.
 */
class RectorOutputParser implements ToolOutputParserInterface
{
    use ExtractsJsonDocument;
    use RelativizesFilePath;

    /** @return CodeIssue[] */
    public function parse(string $stdout, string $toolName): array
    {
        $data = json_decode($this->extractJsonDocument($stdout), true);
        if (!is_array($data)) {
            return [];
        }

        return array_merge($this->changes($data, $toolName), $this->errors($data, $toolName));
    }

    /**
     * @param array<mixed> $data
     * @return CodeIssue[]
     */
    private function changes(array $data, string $toolName): array
    {
        $issues = [];
        foreach ($data['file_diffs'] ?? [] as $diff) {
            if (!is_array($diff) || !isset($diff['file'], $diff['changes']) || !is_array($diff['changes'])) {
                continue;
            }
            foreach ($diff['changes'] as $change) {
                if (!is_array($change) || !isset($change['rector'], $change['line'])) {
                    continue;
                }
                $rule = $this->shortName((string) $change['rector']);
                $issues[] = new CodeIssue(
                    $this->relativizePath((string) $diff['file']),
                    max(1, (int) $change['line']),
                    null,
                    null,
                    "Rector would change this line ($rule).",
                    $rule,
                    'warning',
                    $toolName
                );
            }
        }
        return $issues;
    }

    /**
     * @param array<mixed> $data
     * @return CodeIssue[]
     */
    private function errors(array $data, string $toolName): array
    {
        $issues = [];
        foreach ($data['errors'] ?? [] as $error) {
            if (!is_array($error) || !isset($error['file'], $error['message'])) {
                continue;
            }
            $issues[] = new CodeIssue(
                $this->relativizePath((string) $error['file']),
                max(1, (int) ($error['line'] ?? 1)),
                null,
                null,
                (string) $error['message'],
                'RectorError',
                'error',
                $toolName
            );
        }
        return $issues;
    }

    private function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
