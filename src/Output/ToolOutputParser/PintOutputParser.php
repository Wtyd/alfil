<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\ToolOutputParser;

use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\ToolOutputParser\Concerns\ExtractsJsonDocument;

/**
 * Parses Pint's report (`--test --format=json -v`), which is that of php-cs-fixer:
 * {"files":[{"name":"src/A.php","appliedFixers":["array_syntax"],"diff":"…"}]}.
 * Run by an AI agent, Pint 1.27 and later print one of their own, whatever the
 * options: {"tool":"pint","files":[{"path":"src/A.php","fixers":["array_syntax"]}]}.
 * Both name the rules a file breaks but not the lines, so every issue points at
 * line 1 of its file.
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
            $name = $file['name'] ?? $file['path'] ?? null;
            $fixers = $file['appliedFixers'] ?? $file['fixers'] ?? null;
            if (!is_string($name) || !is_array($fixers)) {
                continue;
            }
            $path = $this->relativizePath($name);
            foreach ($fixers as $fixer) {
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
