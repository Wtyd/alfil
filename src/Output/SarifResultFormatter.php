<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Output;

use Wtyd\Alfil\Configuration\Deprecation;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\ToolOutputParser\ToolOutputParserRegistry;

/**
 * Produces SARIF 2.1.0 JSON format for GitHub Code Scanning.
 *
 * @see https://docs.github.com/en/code-security/code-scanning/integrating-with-code-scanning/sarif-support-for-code-scanning
 */
class SarifResultFormatter implements ResultFormatter
{
    use RelativizesFilePath;

    private const SCHEMA = 'https://raw.githubusercontent.com/oasis-tcs/sarif-spec/main/sarif-2.1/schema/sarif-schema-2.1.0.json';

    private const TOOL_URIS = [
        'phpstan'       => 'https://phpstan.org',
        'phpcs'         => 'https://github.com/PHPCSStandards/PHP_CodeSniffer',
        'psalm'         => 'https://psalm.dev',
        'phpmd'         => 'https://phpmd.org',
        'parallel-lint' => 'https://github.com/php-parallel-lint/PHP-Parallel-Lint',
        'phpcpd'        => 'https://github.com/phpcpd-next/phpcpd',
        'php-cs-fixer'  => 'https://cs.symfony.com',
        'pint'          => 'https://laravel.com/docs/pint',
        'rector'        => 'https://getrector.com',
    ];

    private ToolOutputParserRegistry $parserRegistry;

    public function __construct(?ToolOutputParserRegistry $parserRegistry = null)
    {
        $this->parserRegistry = $parserRegistry ?? new ToolOutputParserRegistry();
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) Aggregates issues across multiple tools into SARIF runs
     * @SuppressWarnings(PHPMD.NPathComplexity) Aggregates issues across multiple tools into SARIF runs
     */
    public function format(FlowResult $result): string
    {
        /** @var array<string, CodeIssue[]> */
        $issuesByTool = [];

        foreach ($result->getJobResults() as $jobResult) {
            $stdout = $jobResult->getStdout();
            if ($stdout === null || $stdout === '') {
                continue;
            }

            $parser = $this->parserRegistry->getParser($jobResult->getType());
            if ($parser === null) {
                continue;
            }

            $issues = $parser->parse($stdout, $jobResult->getType());
            if (empty($issues)) {
                continue;
            }

            $toolName = $jobResult->getType();
            if (!isset($issuesByTool[$toolName])) {
                $issuesByTool[$toolName] = [];
            }
            array_push($issuesByTool[$toolName], ...$issues);
        }

        $runs = [];
        foreach ($issuesByTool as $toolName => $issues) {
            $runs[] = $this->buildRun($toolName, $issues);
        }

        // Always include at least one empty run if no issues found
        if (empty($runs)) {
            $runs[] = [
                'tool' => ['driver' => ['name' => 'alfil']],
                'results' => [],
            ];
        }

        $runs[0]['properties'] = $this->buildPropertiesBlock($result->getConfigValidation());

        $sarif = [
            '$schema' => self::SCHEMA,
            'version' => '2.1.0',
            'runs'    => $runs,
        ];

        $json = json_encode($sarif, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json !== false ? $json : '{"error": "SARIF encoding failed"}';
    }

    /**
     * @param CodeIssue[] $issues
     * @return array<string, mixed>
     */
    private function buildRun(string $toolName, array $issues): array
    {
        $rules = [];
        $ruleIndex = [];
        $results = [];

        foreach ($issues as $issue) {
            $ruleId = $issue->getRuleId();
            if (!isset($ruleIndex[$ruleId])) {
                $ruleIndex[$ruleId] = count($rules);
                $rules[] = [
                    'id' => $ruleId,
                    'shortDescription' => ['text' => $ruleId],
                ];
            }

            $region = ['startLine' => $issue->getLine()];
            if ($issue->getEndLine() !== null) {
                $region['endLine'] = $issue->getEndLine();
            }
            if ($issue->getColumn() !== null) {
                $region['startColumn'] = $issue->getColumn();
            }

            $results[] = [
                'ruleId'    => $ruleId,
                'ruleIndex' => $ruleIndex[$ruleId],
                'level'     => $this->mapLevel($issue->getSeverity()),
                'message'   => ['text' => $issue->getMessage()],
                'locations' => [
                    [
                        'physicalLocation' => [
                            'artifactLocation' => ['uri' => $this->relativizePath($issue->getFile())],
                            'region' => $region,
                        ],
                    ],
                ],
            ];
        }

        $driver = [
            'name'  => $toolName,
            'rules' => $rules,
        ];
        if (isset(self::TOOL_URIS[$toolName])) {
            $driver['informationUri'] = self::TOOL_URIS[$toolName];
        }

        return [
            'tool'    => ['driver' => $driver],
            'results' => $results,
        ];
    }

    /**
     * Always-present `properties` block under runs[0] with `warnings` and
     * `deprecations` from the parsing-time ValidationResult. Empty arrays when
     * no validation attached. SARIF 2.1.0 admits arbitrary properties at the
     * run level (`run.properties` is `propertyBag`).
     *
     * @return array{warnings: string[], deprecations: array<int, array<string, string>>}
     */
    private function buildPropertiesBlock(?ValidationResult $validation): array
    {
        if ($validation === null) {
            return ['warnings' => [], 'deprecations' => []];
        }

        $warnings = array_values(array_filter(
            $validation->getWarnings(),
            fn (string $warning): bool => strpos($warning, 'skipped') === false
        ));

        $deprecations = array_map(
            fn (Deprecation $deprecation): array => $deprecation->toArray(),
            $validation->getDeprecations()
        );

        return ['warnings' => $warnings, 'deprecations' => $deprecations];
    }

    private function mapLevel(string $severity): string
    {
        switch ($severity) {
            case 'critical':
            case 'error':
                return 'error';
            case 'warning':
                return 'warning';
            case 'info':
                return 'note';
            default:
                return 'none';
        }
    }
}
