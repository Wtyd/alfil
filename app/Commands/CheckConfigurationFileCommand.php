<?php

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\App\Commands\Concerns\EmitsStderr;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesDiagnosticFormat;
use Wtyd\Alfil\App\Commands\Concerns\WritesPayload;
use Wtyd\Alfil\Configuration\AbandonedPhpcpd;
use Wtyd\Alfil\Configuration\ConfigurationChecker;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\Deprecation;
use Wtyd\Alfil\Configuration\HookConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\RepeatedExecutablePrefix;
use Wtyd\Alfil\Hooks\HooksDirectory;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Output\Inspection\ConfigCheckJsonFormatter;
use Wtyd\Alfil\Output\Inspection\ConfigCheckResult;
use Wtyd\Alfil\Utils\Printer;

class CheckConfigurationFileCommand extends Command
{
    use EmitsStderr;
    use RelativizesFilePath;
    use ResolvesDiagnosticFormat;
    use WritesPayload;

    protected $signature = 'conf:check
                            {--config= : Path to configuration file}
                            {--format= : Output format (text, json)}';
    protected $description = 'Check that the configuration file exists and that it is in the proper format.';

    protected Printer $printer;

    protected ConfigurationParser $configParser;

    protected JobRegistry $jobRegistry;

    protected ConfigurationChecker $checker;

    public function __construct(
        Printer $printer,
        ConfigurationParser $configParser,
        JobRegistry $jobRegistry,
        ConfigurationChecker $checker
    ) {
        $this->printer = $printer;
        $this->configParser = $configParser;
        $this->jobRegistry = $jobRegistry;
        $this->checker = $checker;
        parent::__construct();
    }

    public function handle()
    {
        $configFile = strval($this->option('config'));

        if ($this->resolveDiagnosticFormat() === 'json') {
            return $this->handleJson($configFile);
        }

        try {
            $config = $this->configParser->parse($configFile);
        } catch (\Throwable $e) {
            $this->printer->resultError($e->getMessage());
            return 1;
        }
        $this->noteLegacyHooksDirectory($config);
        $this->noteAbandonedPhpcpd($config);
        $this->noteParallelFlowsWithoutMemoryBudget($config);
        $this->noteRepeatedExecutablePrefixes($config);

        return $this->handleV3($config);
    }

    /**
     * Hooks still installed in `.githooks` are a deprecation of the project,
     * not of its configuration file, but this is the command asked whether
     * anything needs attention before 5.0. Resolved at run time so the
     * directory is the one of the project the command runs in.
     */
    private function noteParallelFlowsWithoutMemoryBudget(ConfigurationResult $config): void
    {
        $flows = $this->checker->parallelFlowsWithoutMemoryBudget($config);
        if ($flows !== []) {
            $config->getValidation()->addWarning(
                "Flows '" . implode("', '", $flows) . "' run jobs in parallel with no 'memory-budget':"
                . ' they admit jobs by cores alone, and together the jobs can use more memory than the machine has.'
            );
        }
    }

    /**
     * conf:check builds each command without the prefix, which depends on the
     * flow: a command that already starts with it would carry it twice.
     */
    private function noteRepeatedExecutablePrefixes(ConfigurationResult $config): void
    {
        $commands = [];
        foreach ($config->getJobs() as $name => $job) {
            try {
                $commands[(string) $name] = $this->jobRegistry->create($job)->buildCommand();
            } catch (\Throwable $e) {
                // The job table reports the error.
            }
        }
        foreach ((new RepeatedExecutablePrefix())->warnings($config, $commands) as $warning) {
            $config->getValidation()->addWarning($warning);
        }
    }

    private function noteLegacyHooksDirectory(ConfigurationResult $config): void
    {
        if ($this->getLaravel()->make(HooksDirectory::class)->isLegacy()) {
            $config->getValidation()->addDeprecation(Deprecation::forLegacyHooksDirectory());
        }
    }

    /** Read from the project the command runs in, like the tools it detects in vendor/bin. */
    private function noteAbandonedPhpcpd(ConfigurationResult $config): void
    {
        $installedJson = getcwd() . DIRECTORY_SEPARATOR . 'vendor/composer/installed.json';
        $deprecation = (new AbandonedPhpcpd())->deprecation($config, $installedJson);
        if ($deprecation !== null) {
            $config->getValidation()->addDeprecation($deprecation);
        }
    }

    private function handleJson(string $configFile): int
    {
        try {
            $config = $this->configParser->parse($configFile);
        } catch (\Throwable $e) {
            return $this->emitJsonError($e->getMessage());
        }
        $this->noteLegacyHooksDirectory($config);
        $this->noteAbandonedPhpcpd($config);
        $this->noteParallelFlowsWithoutMemoryBudget($config);
        $this->noteRepeatedExecutablePrefixes($config);

        $result = $this->buildResult($config);
        $this->writePayload((new ConfigCheckJsonFormatter())->format($result));

        return $result->isValid() ? 0 : 1;
    }

    /**
     * Emit a minimal structured error (read/parse failure) keeping stdout
     * parseable, and signal failure with exit 1 — same as the text path.
     */
    private function emitJsonError(string $message): int
    {
        $this->writePayload((string) json_encode([
            'version' => 2,
            'valid' => false,
            'errors' => [$message],
            'warnings' => [],
            'deprecations' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 1;
    }

    private function buildResult(ConfigurationResult $config): ConfigCheckResult
    {
        $options = $config->getGlobalOptions();

        $errors = $config->getValidation()->getErrors();
        $warnings = $config->getValidation()->getWarnings();

        // Report-path checks (global options) — mirror the text path's filesystem-level validation.
        $reportCheck = $this->checker->validateReportsPaths($options->getReports(), 'flows.options');
        $errors = array_merge($errors, $reportCheck['errors']);
        $warnings = array_merge($warnings, $reportCheck['warnings']);

        $flowsPayload = [];
        foreach ($config->getFlows() as $name => $flow) {
            $flowsPayload[] = [
                'name' => $name,
                'meta' => $flow->isMetaFlow(),
                'jobs' => $flow->getJobs(),
                'flows' => $flow->getFlowReferences(),
            ];
            $flowOptions = $flow->getOptions();
            if ($flowOptions !== null) {
                $flowCheck = $this->checker->validateReportsPaths($flowOptions->getReports(), "flows.$name.options");
                $errors = array_merge($errors, $flowCheck['errors']);
                $warnings = array_merge($warnings, $flowCheck['warnings']);
            }
        }

        $deprecations = [];
        foreach ($config->getValidation()->getDeprecations() as $deprecation) {
            $deprecations[] = $deprecation->toArray();
        }

        return ConfigCheckResult::forV3(
            $config->getFilePath(),
            $config->getLocalFilePath(),
            $this->buildOptionsPayload($options),
            $this->buildHooksPayload($config->getHooks()),
            $flowsPayload,
            $this->buildJobsPayload($config->getJobs(), $config->getValidation()->getRejectedJobs()),
            [
                'errors' => array_values($errors),
                'warnings' => array_values($warnings),
                'deprecations' => $deprecations,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOptionsPayload(OptionsConfiguration $options): array
    {
        $timeBudget = $options->getTimeBudget();
        $memoryBudget = $options->getMemoryBudget();

        return [
            'processes' => $options->getProcesses(),
            'failFast' => $options->isFailFast(),
            'mainBranch' => $options->getMainBranch(),
            'fastBranchFallback' => $options->getFastBranchFallback(),
            'executablePrefix' => $options->getExecutablePrefix(),
            // Cast so the shape does not depend on the content: an empty PHP array
            // would encode as `[]` and break consumers unmarshalling a map.
            'reports' => (object) $options->getReports(),
            'timeBudget' => $timeBudget === null ? null : [
                'warnAfter' => $timeBudget->getWarnAfter(),
                'failAfter' => $timeBudget->getFailAfter(),
            ],
            'memoryBudget' => $memoryBudget === null ? null : [
                'warnAbove' => $memoryBudget->getWarnAbove(),
                'failAbove' => $memoryBudget->getFailAbove(),
            ],
            'allocator' => $options->getAllocator(),
            'stats' => $options->isStats(),
            'historySize' => $options->getHistorySize(),
            'mergeFiles' => $options->reviewsWholeMerge() ? 'all' : 'own',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildHooksPayload(?HookConfiguration $hooks): array
    {
        if ($hooks === null) {
            return [];
        }

        $payload = [];
        foreach ($hooks->getAll() as $event => $refs) {
            $targets = [];
            foreach ($refs as $ref) {
                $targets[] = [
                    'target' => $ref->getTarget(),
                    'onlyOn' => $ref->getOnlyOnBranches(),
                    'excludeOn' => $ref->getExcludeOnBranches(),
                    'onlyFiles' => $ref->getOnlyFiles(),
                    'excludeFiles' => $ref->getExcludeFiles(),
                ];
            }
            $payload[] = ['event' => $event, 'targets' => $targets];
        }

        return $payload;
    }

    /**
     * @param array<string, \Wtyd\Alfil\Configuration\JobConfiguration> $jobs
     * @param array<string, string[]> $rejectedJobs jobs the parser refused to build
     * @return array<int, array<string, mixed>>
     */
    private function buildJobsPayload(array $jobs, array $rejectedJobs = []): array
    {
        $payload = [];

        // A rejected job never became a JobConfiguration, so it has no command to
        // report — but it is the most broken job in the file and must not be the
        // only one missing from the list a consumer iterates.
        foreach ($rejectedJobs as $name => $errors) {
            $payload[] = [
                'name' => $name,
                'command' => '',
                'status' => 'error',
                'issues' => array_values($errors),
            ];
        }

        foreach ($jobs as $name => $job) {
            try {
                $jobInstance = $this->jobRegistry->create($job);
                $coresOverride = $jobInstance->getCoresOverride();
                if ($coresOverride !== null) {
                    $jobInstance->applyThreadLimit($coresOverride);
                }
                $command = $jobInstance->buildCommand();
                $issues = $this->checker->validateJob($jobInstance, $job);
                $status = empty($issues) ? 'ok' : 'warning';
            } catch (\Throwable $e) {
                $command = '(error: ' . $e->getMessage() . ')';
                $issues = [$e->getMessage()];
                $status = 'error';
            }
            $payload[] = [
                'name' => $name,
                'command' => $command,
                'status' => $status,
                'issues' => array_values($issues),
            ];
        }

        return $payload;
    }

    protected function handleV3(ConfigurationResult $config): int
    {
        $this->printer->info('Configuration file: ' . $this->relativizePath($config->getFilePath()));
        if ($config->getLocalFilePath() !== null) {
            $this->printer->info('Local override: ' . $this->relativizePath($config->getLocalFilePath()));
        }
        $this->line('');

        $hasErrors = false;

        // Show errors
        if ($config->hasErrors()) {
            $this->error('The configuration file has some errors');
            foreach ($config->getValidation()->getErrors() as $error) {
                $this->printer->resultError($error);
            }
            $hasErrors = true;
        }

        // Options table
        $options = $config->getGlobalOptions();
        $optionRows = [
            ['processes', (string) $options->getProcesses()],
            ['fail-fast', $options->isFailFast() ? 'true' : 'false'],
        ];
        if ($options->hasKey('main-branch') && $options->getMainBranch() !== null) {
            $optionRows[] = ['main-branch', $options->getMainBranch()];
        }
        if ($options->hasKey('fast-branch-fallback')) {
            $optionRows[] = ['fast-branch-fallback', $options->getFastBranchFallback()];
        }
        if ($options->getExecutablePrefix() !== '') {
            $optionRows[] = ['executable-prefix', $options->getExecutablePrefix()];
        }
        if (!empty($options->getReports())) {
            foreach ($options->getReports() as $format => $path) {
                $optionRows[] = ["reports.$format", $path];
            }
        }
        $timeBudget = $options->getTimeBudget();
        if ($timeBudget !== null) {
            if ($timeBudget->getWarnAfter() !== null) {
                $optionRows[] = ['time-budget.warn-after', $timeBudget->getWarnAfter() . 's'];
            }
            if ($timeBudget->getFailAfter() !== null) {
                $optionRows[] = ['time-budget.fail-after', $timeBudget->getFailAfter() . 's'];
            }
        }
        $memoryBudget = $options->getMemoryBudget();
        if ($memoryBudget !== null) {
            if ($memoryBudget->getWarnAbove() !== null) {
                $optionRows[] = ['memory-budget.warn-above', $memoryBudget->getWarnAbove() . ' MB'];
            }
            if ($memoryBudget->getFailAbove() !== null) {
                $optionRows[] = ['memory-budget.fail-above', $memoryBudget->getFailAbove() . ' MB'];
            }
        }
        if ($options->hasKey('allocator')) {
            $optionRows[] = ['allocator', $options->getAllocator()];
        }
        if ($options->hasKey('stats')) {
            $optionRows[] = ['stats', $options->isStats() ? 'true' : 'false'];
        }
        if ($options->hasKey('history-size')) {
            $optionRows[] = ['history-size', (string) $options->getHistorySize()];
        }
        if ($options->hasKey('merge-files')) {
            $optionRows[] = ['merge-files', $options->reviewsWholeMerge() ? 'all' : 'own'];
        }
        $this->table(['Option', 'Value'], $optionRows);

        // Validate reports paths (filesystem-level — structural errors are caught
        // in OptionsConfiguration::fromArray and surfaced via the validation result).
        if ($this->validateReportsPaths($options->getReports(), 'flows.options')) {
            $hasErrors = true;
        }

        // Hooks table
        $hooks = $config->getHooks();
        if ($hooks !== null) {
            $hookRows = [];
            foreach ($hooks->getAll() as $event => $refs) {
                $targetDescriptions = array_map(function ($ref) {
                    $desc = $ref->getTarget();
                    $conditions = [];
                    if (!empty($ref->getOnlyOnBranches())) {
                        $conditions[] = 'on: ' . implode(',', $ref->getOnlyOnBranches());
                    }
                    if (!empty($ref->getExcludeOnBranches())) {
                        $conditions[] = 'exclude-on: ' . implode(',', $ref->getExcludeOnBranches());
                    }
                    if (!empty($ref->getOnlyFiles())) {
                        $conditions[] = 'files: ' . implode(',', $ref->getOnlyFiles());
                    }
                    if (!empty($ref->getExcludeFiles())) {
                        $conditions[] = 'exclude: ' . implode(',', $ref->getExcludeFiles());
                    }
                    if (!empty($conditions)) {
                        $desc .= ' [' . implode('; ', $conditions) . ']';
                    }
                    return $desc;
                }, $refs);
                $hookRows[] = [$event, implode(', ', $targetDescriptions)];
            }
            if (!empty($hookRows)) {
                $this->line('');
                $this->table(['Hook Event', 'Targets'], $hookRows);
            }
        }

        // Flows table — meta-flows are distinguished by a (meta) tag and show their expanded references
        $flows = $config->getFlows();
        if (!empty($flows)) {
            $flowRows = [];
            foreach ($flows as $name => $flow) {
                if ($flow->isMetaFlow()) {
                    $flowRows[] = [$name . ' (meta)', '→ ' . implode(', ', $flow->getFlowReferences())];
                    continue;
                }
                $flowRows[] = [$name, implode(', ', $flow->getJobs())];
            }
            $this->line('');
            $this->table(['Flow', 'Jobs / Flows'], $flowRows);

            foreach ($flows as $name => $flow) {
                $flowOptions = $flow->getOptions();
                if ($flowOptions === null) {
                    continue;
                }
                if ($this->validateReportsPaths($flowOptions->getReports(), "flows.$name.options")) {
                    $hasErrors = true;
                }
            }
        }

        // Jobs table with command and validation status
        $hasValidationWarnings = false;
        $jobs = $config->getJobs();
        $rejectedJobs = $config->getValidation()->getRejectedJobs();
        if (!empty($jobs) || !empty($rejectedJobs)) {
            $jobRows = [];
            // Jobs the parser refused to build have no command; listing them
            // keeps the table in step with the JSON payload instead of hiding
            // the file's worst offenders behind the error block alone.
            foreach ($rejectedJobs as $name => $errors) {
                $jobRows[] = [$name, '—', '<fg=red>' . implode('; ', $errors) . '</>'];
                $hasValidationWarnings = true;
            }
            foreach ($jobs as $name => $job) {
                try {
                    $jobInstance = $this->jobRegistry->create($job);
                    // Apply the declared cores override so the rendered command
                    // reflects the user's intent (cores wins over the native
                    // flag, native flag-only is promoted as cores). conf:check
                    // does not have flow context, so the budget clamp is NOT
                    // applied — the table shows the declared value, not the
                    // runtime-clamped one.
                    $coresOverride = $jobInstance->getCoresOverride();
                    if ($coresOverride !== null) {
                        $jobInstance->applyThreadLimit($coresOverride);
                    }
                    $command = $jobInstance->buildCommand();
                    $status = $this->validateJob($jobInstance, $job);
                    if ($status !== '<fg=green>✔</>') {
                        $hasValidationWarnings = true;
                    }
                } catch (\Throwable $e) {
                    $command = '(error: ' . $e->getMessage() . ')';
                    $status = '<fg=red>error</>';
                    $hasValidationWarnings = true;
                }
                $jobRows[] = [$name, $this->checker->truncateCommand($command), $status];
            }
            $this->line('');
            $this->table(['Job', 'Command', 'Status'], $jobRows);
        }

        // Deprecations to stderr (non-payload), normal warnings to stdout.
        // Both share the warnings[] list inside ValidationResult so JSON/SARIF
        // consumers don't lose information; here we route by source.
        $deprecationMessages = [];
        foreach ($config->getValidation()->getDeprecations() as $deprecation) {
            $message = $deprecation->getWarningMessage();
            $deprecationMessages[$message] = true;
            $this->emitStderr("⚠️  $message");
        }
        foreach ($config->getValidation()->getWarnings() as $warning) {
            if (isset($deprecationMessages[$warning])) {
                continue;
            }
            $this->printer->resultWarning($warning);
        }

        if (!$hasErrors) {
            $this->line('');
            if ($hasValidationWarnings) {
                $this->warn('The configuration format is correct, but some jobs have validation warnings (see Status column).');
            } else {
                $this->info('The configuration file has the correct format.');
            }
        }

        return $hasErrors ? 1 : 0;
    }

    /**
     * @param \Wtyd\Alfil\Jobs\JobAbstract $jobInstance
     * @param \Wtyd\Alfil\Configuration\JobConfiguration $jobConfig
     */
    private function validateJob($jobInstance, $jobConfig): string
    {
        $warnings = $this->checker->validateJob($jobInstance, $jobConfig);

        if (empty($warnings)) {
            return '<fg=green>✔</>';
        }

        return '<fg=red>' . implode('; ', $warnings) . '</>';
    }

    /**
     * Render the report-path checks via the printer. Returns true when any
     * error was emitted so the caller can mark the overall result as failed.
     *
     * @param array<string, string> $reports
     */
    private function validateReportsPaths(array $reports, string $context): bool
    {
        $result = $this->checker->validateReportsPaths($reports, $context);
        foreach ($result['errors'] as $error) {
            $this->printer->resultError($error);
        }
        foreach ($result['warnings'] as $warning) {
            $this->printer->resultWarning($warning);
        }
        return !empty($result['errors']);
    }
}
