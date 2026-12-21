<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output\ToolOutputParser;

use Wtyd\Alfil\Output\CodeIssue;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;

/**
 * Parses phpcpd's plain text report, its only output on stdout (`--log-pmd`
 * writes XML to a file). Each clone is a block of positions:
 *
 *   - /abs/src/A.php:5-19 (14 lines)
 *     /abs/src/B.php:5-19
 *
 * One issue per position, citing the others. A position can belong to two
 * clones, so the fingerprint also takes the end line and the other
 * positions.
 */
class PhpcpdOutputParser implements ToolOutputParserInterface
{
    use RelativizesFilePath;

    private const POSITION = '/^\s+(?:- )?(.+):(\d+)-(\d+)(?: \(\d+ lines?\))?\s*$/';

    /** @return CodeIssue[] */
    public function parse(string $stdout, string $toolName): array
    {
        $issues = [];
        foreach ($this->clones($stdout) as $clone) {
            foreach ($clone as $i => $position) {
                $others = array_values(array_diff_key($clone, [$i => true]));
                $issues[] = new CodeIssue(
                    $position['file'],
                    $position['start'],
                    $position['end'],
                    null,
                    sprintf(
                        'Lines %d-%d are duplicated in %s.',
                        $position['start'],
                        $position['end'],
                        implode(', ', array_column($others, 'label'))
                    ),
                    'DuplicatedCode',
                    'warning',
                    $toolName,
                    $position['end'] . '|' . implode('|', array_column($others, 'label'))
                );
            }
        }
        return $issues;
    }

    /**
     * @return array<int, array<int, array{file: string, start: int, end: int, label: string}>>
     */
    private function clones(string $stdout): array
    {
        $clones = [];
        $current = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            if (preg_match(self::POSITION, $line, $match) !== 1) {
                $current = $this->close($clones, $current);
                continue;
            }
            if (strpos(ltrim($line), '- ') === 0) {
                $current = $this->close($clones, $current);
            }
            $file = $this->relativizePath($match[1]);
            $current[] = [
                'file'  => $file,
                'start' => (int) $match[2],
                'end'   => (int) $match[3],
                'label' => "$file:$match[2]-$match[3]",
            ];
        }
        $this->close($clones, $current);

        return $clones;
    }

    /**
     * A clone needs two positions; anything shorter is not one.
     *
     * @param array<int, array<int, array{file: string, start: int, end: int, label: string}>> $clones
     * @param array<int, array{file: string, start: int, end: int, label: string}> $current
     * @return array{} the clone being read, emptied
     */
    private function close(array &$clones, array $current): array
    {
        if (count($current) > 1) {
            $clones[] = $current;
        }
        return [];
    }
}
