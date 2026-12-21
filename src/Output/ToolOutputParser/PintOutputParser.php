<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\ToolOutputParser;

use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\ToolOutputParser\Concerns\ExtractsJsonDocument;

/**
 * Parses Pint's report (`--test --format=json`):
 * {"tool":"pint","result":"fail","files":[{"path":"src/A.php","fixers":["array_syntax"]}]}.
 * Pint names the rules a file breaks but not the lines, so every issue
 * points at line 1 of its file.
 */
class PintOutputParser implements ToolOutputParserInterface
{
    use ExtractsJsonDocument;
    use RelativizesFilePath;

    /** @return CodeIssue[] */
    public function parse(string $stdout, string $toolName): array
    {
        $data = json_decode($this->extractJsonDocument($stdout), true);
        if (!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
            return [];
        }

        $issues = [];
        foreach ($data['files'] as $file) {
            if (!is_array($file) || !isset($file['path'], $file['fixers']) || !is_array($file['fixers'])) {
                continue;
            }
            $path = $this->relativizePath((string) $file['path']);
            foreach ($file['fixers'] as $fixer) {
                $issues[] = new CodeIssue(
                    $path,
                    1,
                    null,
                    null,
                    "The code style breaks '$fixer'; Pint does not say on which line.",
                    (string) $fixer,
                    'warning',
                    $toolName
                );
            }
        }
        return $issues;
    }
}
