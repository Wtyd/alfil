<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Jobs;

/**
 * phpmd has unique positional ordering: executable paths ansi rules [flags]
 * This requires a custom buildCommand().
 */
class PhpmdJob extends JobAbstract
{
    public const SUPPORTS_FAST = true;

    private bool $useJsonFormat = false;

    protected const ARGUMENT_MAP = [
        'exclude'        => ['flag' => '--exclude', 'type' => 'csv', 'separator' => ' '],
        'cache'          => ['flag' => '--cache', 'type' => 'boolean'],
        'cache-file'     => ['type' => 'key_value'],
        'cache-strategy' => ['type' => 'key_value'],
        'suffixes'       => ['type' => 'key_value'],
        'baseline-file'  => ['type' => 'key_value'],
    ];

    public static function getDefaultExecutable(): string
    {
        return 'phpmd';
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    public function applyStructuredOutputFormat(): bool
    {
        $this->useJsonFormat = true;
        return true;
    }

    /** @return string[] */
    public function getCachePaths(): array
    {
        return [$this->args['cache-file'] ?? '.phpmd.result-cache.php'];
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) PHPMD requires positional args + flag iteration
     * @SuppressWarnings(PHPMD.NPathComplexity) Positional args + format switch + flag iteration
     */
    public function buildCommand(): string
    {
        $command = $this->getEffectiveExecutable();

        // Positional: paths (comma-separated), format, rules
        $command .= ' ' . implode(',', $this->pathsForCommand());
        $format = $this->useJsonFormat ? 'json' : 'ansi';
        $command .= ' ' . $format;
        $command .= ' ' . ($this->args['rules'] ?? 'cleancode,codesize,design,naming,unusedcode');

        // Flags from ARGUMENT_MAP
        foreach (static::ARGUMENT_MAP as $key => $spec) {
            if (!array_key_exists($key, $this->args) || empty($this->args[$key])) {
                continue;
            }
            $value = $this->args[$key];
            $flag = $spec['flag'] ?? '';
            switch ($spec['type']) {
                case 'csv':
                    $list = is_array($value) ? implode(',', $value) : $value;
                    $sep = $spec['separator'] ?? '=';
                    $command .= " $flag" . $sep . '"' . $list . '"';
                    break;
                case 'boolean':
                    $command .= " $flag";
                    break;
                case 'key_value':
                    $command .= " --$key=$value";
                    break;
            }
        }

        if (!empty($this->args['other-arguments'])) {
            $command .= ' ' . $this->args['other-arguments'];
        }

        if ($this->cliExtraArguments !== '') {
            $command .= ' ' . $this->cliExtraArguments;
        }

        return $command;
    }
}
