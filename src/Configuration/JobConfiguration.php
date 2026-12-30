<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Configuration;

use Wtyd\Alfil\Configuration\KeySuggestion;
use Wtyd\Alfil\Execution\ExecutionMode;
use Wtyd\Alfil\Jobs\CommitMessage\CommitMessagePresets;
use Wtyd\Alfil\Jobs\JobRegistry;

/** @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Validation of type, execution mode, arguments, and common keys */
class JobConfiguration
{
    /**
     * Tool type → native threading argument key. When both `cores` and this
     * key are set, `cores` wins and conf:check emits a warning. phpstan is
     * absent on purpose: it has no CLI flag for workers (the .neon decides).
     */
    private const THREAD_ARG_KEYS = [
        'phpcs'         => 'parallel',
        'phpcbf'        => 'parallel',
        'psalm'         => 'threads',
        'parallel-lint' => 'jobs',
        'paratest'      => 'processes',
        'pest'          => 'processes',
    ];

    /**
     * Tool types that have no internal parallelism. Declaring `cores: N > 1`
     * on these reserves slots in the budget without benefit (the tool still
     * uses one core) and slows admission of other jobs. `custom` is excluded
     * on purpose: scripts may have their own concurrency the system cannot
     * inspect, so the user is trusted there.
     */
    private const SINGLE_THREADED_TYPES = ['phpmd', 'phpunit', 'phpcpd'];

    /**
     * camelCase keys deprecated in 3.3 and removed in 4.0, each with the
     * canonical kebab-case form the error points at. Closed list.
     */
    private const REMOVED_KEY_MAP = [
        'executablePath'     => 'executable-path',
        'otherArguments'     => 'other-arguments',
        'ignoreErrorsOnExit' => 'ignore-errors-on-exit',
        'failFast'           => 'fail-fast',
    ];

    /** Values `runner` accepts on a `pest` job; anything else falls back to 'binary' (PestJob). */
    private const PEST_RUNNERS = ['binary', 'artisan'];

    private string $name;

    private string $type;

    /** @var array<string, mixed> Tool-specific arguments (everything except 'type') */
    private array $config;

    /** Whether `paths` holds the files of the run instead of what the configuration declares. */
    private bool $pathsAreInputFiles = false;

    /** @param array<string, mixed> $config */
    public function __construct(string $name, string $type, array $config)
    {
        $this->name = $name;
        $this->type = $type;
        $this->config = $config;
    }

    /**
     * Build from raw config entry. Validates type against the registry.
     *
     * @param string $name Job name (the key in 'jobs' section)
     * @param array<string, mixed> $raw The job definition array
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) Validates type, execution mode, custom keys, and tool arguments
     * @SuppressWarnings(PHPMD.NPathComplexity) Each validation check adds an independent early-return branch
     */
    public static function fromArray(
        string $name,
        array $raw,
        ValidationResult $result,
        JobRegistry $jobRegistry
    ): ?self {
        if (!array_key_exists('type', $raw)) {
            $result->addError("Job '$name' is missing the required 'type' key.");
            return null;
        }

        $type = $raw['type'];

        if (!is_string($type)) {
            $result->addError("Job '$name': 'type' must be a string.");
            return null;
        }

        if ($type !== 'custom' && !$jobRegistry->isSupported($type)) {
            $result->addError("Job '$name': type '$type' is not a supported tool.");
            return null;
        }

        if (self::rejectRemovedKeys($name, $raw, $result)) {
            return null;
        }

        if ($type === 'custom' && !array_key_exists('script', $raw) && !array_key_exists('executable-path', $raw)) {
            $result->addError("Job '$name': custom jobs require a 'script' or 'executable-path' key.");
            return null;
        }

        // A `script` job is its executable plus arguments — with neither key it
        // builds an empty command that exits 0, so the job would be reported as
        // passing while running nothing.
        if ($type === 'script' && !array_key_exists('executable-path', $raw)) {
            $result->addError("Job '$name': script jobs require an 'executable-path' key.");
            return null;
        }

        $config = $raw;
        unset($config['type']);

        if (array_key_exists('execution', $config)) {
            if (!is_string($config['execution']) || !ExecutionMode::isValid($config['execution'])) {
                $result->addError("Job '$name': 'execution' must be one of: " . implode(', ', ExecutionMode::ALL) . ".");
                return null;
            }
        }

        if ($type === 'custom' || $type === 'script') {
            self::validateMapLessJobKeys($name, $type, $config, $result);
        } elseif ($type === 'commit-msg') {
            self::validateCommitMsgKeys($name, $config, $result);
        } else {
            self::validateArguments($name, $type, $config, $jobRegistry, $result);
        }

        // commit-msg is an inline job: cores/memory do not apply and its own
        // validator already rejects them and validates warn-after/fail-after
        // (REQ-009/014). Running the generic key validators here would emit
        // duplicate or contradictory errors.
        if ($type !== 'commit-msg') {
            self::validateCoresKey($name, $type, $config, $result);
            self::validateThresholdKeys($name, $config, $result);
            self::validateMemoryKey($name, $config, $result);
            self::validateExecutablePrefixKey($name, $config, $result);
        }

        return new self($name, $type, $config);
    }

    /**
     * A job's own `executable-prefix` wins over the one it inherits, and `''`
     * or `null` ask for none. Any other value was read as "none" as well: the
     * job ran without its own prefix and without the inherited one, and
     * `conf:check` called the file valid.
     *
     * @param array<string, mixed> $config
     */
    private static function validateExecutablePrefixKey(string $name, array $config, ValidationResult $result): void
    {
        $prefix = $config['executable-prefix'] ?? null;
        if ($prefix !== null && !is_string($prefix)) {
            $result->addError("Job '$name': 'executable-prefix' must be a string or null.");
        }
    }

    /**
     * The camelCase keys removed in 4.0 are rejected outright rather than left
     * to the unknown-key warning: on a mapped type that warning would let the
     * job run with the default executable, and on `custom` it would surface as
     * the unrelated "requires script or executable-path" error. Every removed
     * key present is reported, not just the first.
     *
     * @param array<string, mixed> $raw
     * @return bool true when at least one removed key was found
     */
    private static function rejectRemovedKeys(string $name, array $raw, ValidationResult $result): bool
    {
        $found = false;

        foreach (self::REMOVED_KEY_MAP as $oldKey => $newKey) {
            if (array_key_exists($oldKey, $raw)) {
                $result->addError("Job '$name': key '$oldKey' was removed in 4.0. Use '$newKey'.");
                $found = true;
            }
        }

        return $found;
    }

    /**
     * Validate the optional `memory` key in two equivalent forms:
     *
     *  - Short form (`memory: 2000`): positive integer (MB). Acts as warn-above
     *    threshold and, when a `memory-budget` exists at flow level, also as
     *    scheduler reservation.
     *  - Extended form (`memory: { warn-above: ..., fail-above: ... }`):
     *    explicit thresholds, no reservation.
     *
     * @param array<string, mixed> $config
     */
    private static function validateMemoryKey(string $name, array $config, ValidationResult $result): void
    {
        if (!array_key_exists(MemoryThreshold::KEY, $config)) {
            return;
        }

        $value = $config[MemoryThreshold::KEY];

        if (is_int($value)) {
            if ($value < 1) {
                $result->addError("Job '$name': 'memory' must be a positive integer (MB).");
            }
            return;
        }

        if (is_array($value)) {
            MemoryThreshold::fromArray($value, $result, $name);
            return;
        }

        $result->addError(
            "Job '$name': 'memory' must be either a positive integer (MB) or an object "
            . "with 'warn-above'/'fail-above'."
        );
    }

    /**
     * Validate the optional `warn-after` / `fail-after` per-job thresholds.
     * Both must be positive integers (seconds); when both are declared,
     * `warn-after` must be strictly less than `fail-after`.
     *
     * @param array<string, mixed> $config
     */
    private static function validateThresholdKeys(string $name, array $config, ValidationResult $result): void
    {
        $warnAfter = self::extractPositiveInt($name, 'warn-after', $config, $result);
        $failAfter = self::extractPositiveInt($name, 'fail-after', $config, $result);

        if ($warnAfter !== null && $failAfter !== null && $warnAfter >= $failAfter) {
            $result->addError(
                "Job '$name': 'warn-after' ($warnAfter) must be less than 'fail-after' ($failAfter)."
            );
        }

        if (array_key_exists('time-budget', $config)) {
            // BUG-10: hard error so conf:check exits 1. The suggestion stays
            // so the user knows the canonical alternative.
            $result->addError(
                "Job '$name': key 'time-budget' is not valid in jobs; use 'warn-after'/'fail-after' instead."
            );
        }

        self::validateTimeoutKey($name, $config, ['warn-after' => $warnAfter, 'fail-after' => $failAfter], $result);
    }

    /**
     * `timeout` kills the job; the thresholds judge how long it took once it
     * ended. A threshold above the timeout can never be reached.
     *
     * @param array<string, mixed> $config
     * @param array<string, ?int> $thresholds
     */
    private static function validateTimeoutKey(
        string $name,
        array $config,
        array $thresholds,
        ValidationResult $result
    ): void {
        // null is "no limit": what a job writes to drop the timeout it extends.
        if (array_key_exists('timeout', $config) && $config['timeout'] === null) {
            return;
        }
        $timeout = self::extractPositiveInt($name, 'timeout', $config, $result);
        if ($timeout === null) {
            return;
        }
        foreach ($thresholds as $key => $seconds) {
            if ($seconds !== null && $timeout < $seconds) {
                $result->addWarning(
                    "Job '$name': 'timeout' ($timeout) is lower than '$key' ($seconds), which will never be reached."
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function extractPositiveInt(
        string $jobName,
        string $key,
        array $config,
        ValidationResult $result
    ): ?int {
        if (!array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if (!is_int($value) || $value < 1) {
            $result->addError("Job '$jobName': '$key' must be a positive integer (seconds).");
            return null;
        }

        return $value;
    }

    /**
     * Validate a `commit-msg` job (FEAT-16). The type only accepts `rules`,
     * `preset`, `warn-after` and `fail-after` at top level; every other key is
     * rejected as not applicable (REQ-009) — including `paths`, `cores`,
     * `memory` and `executable-path`, which make no sense for an inline,
     * path-agnostic validator. `preset` and `rules` are validated in depth
     * (REQ-010..013).
     *
     * @param array<string, mixed> $config
     */
    private static function validateCommitMsgKeys(string $name, array $config, ValidationResult $result): void
    {
        $allowed = ['rules', 'preset', 'warn-after', 'fail-after'];
        foreach (array_keys($config) as $key) {
            if (!in_array($key, $allowed, true)) {
                $result->addError("Job '$name': key '$key' is not applicable to type 'commit-msg'.");
            }
        }

        // warn-after / fail-after keep the common per-job threshold semantics
        // (REQ-014); validated here so the generic validator can be skipped and
        // not double-report the rejected keys above.
        $warnAfter = self::extractPositiveInt($name, 'warn-after', $config, $result);
        $failAfter = self::extractPositiveInt($name, 'fail-after', $config, $result);
        if ($warnAfter !== null && $failAfter !== null && $warnAfter >= $failAfter) {
            $result->addError("Job '$name': 'warn-after' ($warnAfter) must be less than 'fail-after' ($failAfter).");
        }

        if (array_key_exists('preset', $config)) {
            self::validateCommitMsgPreset($name, $config['preset'], $result);
        }

        if (array_key_exists('rules', $config)) {
            self::validateCommitMsgRules($name, $config['rules'], $result);
        }
    }

    /**
     * @param mixed $preset
     */
    private static function validateCommitMsgPreset(string $name, $preset, ValidationResult $result): void
    {
        if (is_string($preset) && CommitMessagePresets::isKnown($preset)) {
            return;
        }

        $value = is_string($preset) ? $preset : gettype($preset);
        $available = implode("', '", CommitMessagePresets::names());
        $result->addError("Job '$name' (commit-msg): unknown preset '$value'. Available: '$available'.");
    }

    /**
     * @param mixed $rules
     */
    private static function validateCommitMsgRules(string $name, $rules, ValidationResult $result): void
    {
        if (!is_array($rules)) {
            $result->addError("Job '$name' (commit-msg): 'rules' must be an array.");
            return;
        }

        $known = [
            'min-length', 'max-length', 'pattern', 'pattern-message',
            'forbid-trailing-period', 'subject-case', 'forbid-empty', 'merge-allowed',
        ];
        foreach (array_keys($rules) as $key) {
            if (!in_array($key, $known, true)) {
                $result->addWarning("Job '$name' (commit-msg): unknown rule '$key'.");
            }
        }

        self::validateCommitMsgRuleValues($name, $rules, $result);
    }

    /**
     * Per-rule value checks (REQ-013). Each branch is one independent rule
     * contract; the method only reports, it never throws.
     *
     * @param array<string, mixed> $rules
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) One guard per rule in the closed set.
     * @SuppressWarnings(PHPMD.NPathComplexity) Same reason.
     */
    private static function validateCommitMsgRuleValues(string $name, array $rules, ValidationResult $result): void
    {
        $min = self::validateCommitMsgLength($name, 'min-length', $rules, $result);
        $max = self::validateCommitMsgLength($name, 'max-length', $rules, $result);
        if ($min !== null && $max !== null && $min >= $max) {
            $result->addError("Job '$name' (commit-msg): 'min-length' ($min) must be less than 'max-length' ($max).");
        }

        if (array_key_exists('pattern', $rules)) {
            if (!is_string($rules['pattern']) || !self::isValidRegex($rules['pattern'])) {
                $result->addError("Job '$name' (commit-msg): rule 'pattern' is not a valid regular expression.");
            }
        }

        if (array_key_exists('pattern-message', $rules) && !array_key_exists('pattern', $rules)) {
            $result->addWarning("Job '$name' (commit-msg): 'pattern-message' is ignored without 'pattern'.");
        }

        foreach (['forbid-trailing-period', 'forbid-empty', 'merge-allowed'] as $boolKey) {
            if (array_key_exists($boolKey, $rules) && !is_bool($rules[$boolKey])) {
                $result->addError("Job '$name' (commit-msg): rule '$boolKey' must be a boolean.");
            }
        }

        if (array_key_exists('subject-case', $rules)) {
            $case = $rules['subject-case'];
            if ($case !== null && !in_array($case, ['lowercase', 'sentence'], true)) {
                $result->addError(
                    "Job '$name' (commit-msg): rule 'subject-case' must be one of 'lowercase', 'sentence' or null."
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function validateCommitMsgLength(string $name, string $key, array $rules, ValidationResult $result): ?int
    {
        if (!array_key_exists($key, $rules)) {
            return null;
        }
        $value = $rules[$key];
        if (!is_int($value) || $value < 1) {
            $result->addError("Job '$name' (commit-msg): rule '$key' must be a positive integer.");
            return null;
        }
        return $value;
    }

    /**
     * Whether a string is a valid PCRE pattern, without leaking the PHP warning
     * that `preg_match` emits on a malformed pattern (the `@` operator is banned
     * by the project's PHPMD ruleset).
     */
    private static function isValidRegex(string $pattern): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });
        $matched = preg_match($pattern, '');
        restore_error_handler();
        return $matched !== false;
    }

    /**
     * Validate the optional `cores` keyword (positive integer) and the tool's
     * native threading flag, which is interchangeable with `cores` on
     * controllable tools (`parallel`, `threads`, `jobs`, `processes`).
     *
     * Rules:
     *  - `cores` declared: must be positive int. Single-threaded tools warn on
     *    `cores > 1`. When the native flag is also declared, `cores` wins and
     *    a conflict warning fires (no positive-int check on the native flag —
     *    it is being overridden, validating it would be redundant noise).
     *  - `cores` absent and a controllable native flag is declared: validate
     *    it as positive int (symmetric with `cores`).
     *
     * @param array<string, mixed> $config
     */
    private static function validateCoresKey(
        string $name,
        string $type,
        array $config,
        ValidationResult $result
    ): void {
        if (!array_key_exists('cores', $config)) {
            self::validateNativeThreadFlagAsCores($name, $type, $config, $result);
            return;
        }

        $cores = $config['cores'];
        if (!is_int($cores) || $cores < 1) {
            $result->addWarning("Job '$name': 'cores' must be a positive integer.");
            return;
        }

        // The early return is redundant only while SINGLE_THREADED_TYPES and
        // THREAD_ARG_KEYS stay disjoint — a single-threaded type has no native
        // thread flag to warn about. Adding a type to both lists makes this
        // return load-bearing, so do not drop it as dead code.
        if (in_array($type, self::SINGLE_THREADED_TYPES, true) && $cores > 1) {
            $result->addWarning(
                "Job '$name': '$type' is single-threaded; 'cores' ($cores) "
                . "reserves slots in the budget without benefit. Remove the key "
                . "or set 'cores: 1'."
            );
            return;
        }

        if (!isset(self::THREAD_ARG_KEYS[$type])) {
            return;
        }

        $nativeKey = self::THREAD_ARG_KEYS[$type];
        if (array_key_exists($nativeKey, $config)) {
            $nativeValue = $config[$nativeKey];
            $result->addWarning(
                "Job '$name': 'cores' overrides '$nativeKey' "
                . "(cores=$cores, $nativeKey=$nativeValue)."
            );
        }
    }

    /**
     * When `cores` is absent, the tool's native threading flag acts as
     * implicit cores override at runtime (JobAbstract::extractCoresOverride).
     * Apply the same positive-integer guard `cores` enjoys, so a malformed
     * `parallel: -1` does not silently degrade to "ignored at the allocator,
     * still passed verbatim to the tool".
     *
     * @param array<string, mixed> $config
     */
    private static function validateNativeThreadFlagAsCores(
        string $name,
        string $type,
        array $config,
        ValidationResult $result
    ): void {
        if (!isset(self::THREAD_ARG_KEYS[$type])) {
            return;
        }

        $nativeKey = self::THREAD_ARG_KEYS[$type];
        if (!array_key_exists($nativeKey, $config)) {
            return;
        }

        $value = $config[$nativeKey];
        if (!is_int($value) || $value < 1) {
            $result->addWarning("Job '$name': '$nativeKey' must be a positive integer.");
        }
    }

    /**
     * Validate job arguments against the ARGUMENT_MAP of the target job class.
     *
     * @param array<string, mixed> $config
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) Switch covers all ARGUMENT_MAP types
     */
    private static function validateArguments(
        string $name,
        string $type,
        array $config,
        JobRegistry $jobRegistry,
        ValidationResult $result
    ): void {
        $argumentMap = $jobRegistry->getArgumentMap($type);
        if (empty($argumentMap)) {
            return;
        }

        $knownKeys = array_merge(
            array_keys($argumentMap),
            // 'time-budget' is recognised so the unknown-key loop doesn't emit a
            // duplicate warning; the dedicated check in validateTimeBudgetKeys()
            // already rejects it as an error (BUG-10).
            ['executable-path', 'other-arguments', 'ignore-errors-on-exit', 'fail-fast', 'paths', 'rules', 'script', 'accelerable', 'execution', 'executable-prefix', 'cores', 'warn-after', 'fail-after', 'timeout', 'memory', 'time-budget', 'cache-dir', 'junit']
        );

        self::reportUnknownAndCliOnlyJobKeys($name, $type, $config, $knownKeys, $result);

        foreach ($argumentMap as $key => $spec) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];
            $argType = $spec['type'] ?? 'value';

            switch ($argType) {
                case 'boolean':
                    if (!is_bool($value) && !is_int($value)) {
                        $result->addWarning("Job '$name': key '$key' expects a boolean value.");
                    }
                    break;
                case 'paths':
                case 'repeat':
                    if (!is_array($value)) {
                        $result->addWarning("Job '$name': key '$key' expects an array.");
                        break;
                    }
                    // An empty list is not "analyse everything": the command is
                    // built without a single path and most tools answer with a
                    // usage error, so the job fails at run time while
                    // `conf:check` had called the configuration valid. Easy to
                    // reach by accident — a filtered array that came back empty.
                    if ($value === []) {
                        $result->addWarning(
                            "Job '$name': key '$key' is an empty list; the tool will run without any path."
                        );
                    }
                    break;
                case 'csv':
                    if (!is_array($value) && !is_string($value)) {
                        $result->addWarning("Job '$name': key '$key' expects an array or string.");
                    }
                    break;
                case 'value':
                case 'key_value':
                    if (!is_string($value) && !is_int($value)) {
                        $result->addWarning("Job '$name': key '$key' expects a string or integer.");
                    }
                    break;
            }
        }

        // Validate common keys not in ARGUMENT_MAP but used by the system
        self::validateCommonKeys($name, $config, $argumentMap, $result);
        self::validateJunitKey($name, $config, $result);

        if ($type === 'pest') {
            self::validatePestRunner($name, $config, $result);
        }
    }

    /**
     * `runner` is consumed by PestJob's constructor before any generic
     * validation — anything other than 'artisan' silently selects the binary
     * runner, so a typo (`artizan`) went unnoticed by conf:check and at run
     * time. Warn (not error: the fallback still runs) with the did-you-mean
     * suggestion the unknown-key path already offers.
     *
     * @param array<string, mixed> $config
     */
    private static function validatePestRunner(string $name, array $config, ValidationResult $result): void
    {
        if (!array_key_exists('runner', $config)) {
            return;
        }
        $runner = $config['runner'];
        if (is_string($runner) && in_array($runner, self::PEST_RUNNERS, true)) {
            return;
        }
        $shown = is_scalar($runner) ? (string) $runner : gettype($runner);
        $suggestion = is_string($runner) ? KeySuggestion::suggestionFor($runner, self::PEST_RUNNERS) : '';
        $result->addWarning(
            "Job '$name': unknown value '$shown' for 'runner' (valid: " . implode(', ', self::PEST_RUNNERS)
            . "); falling back to 'binary'." . $suggestion
        );
    }

    /**
     * Validate common config keys (paths, rules) that may not be in the ARGUMENT_MAP
     * but are handled directly by the job's buildCommand().
     *
     * @param array<string, mixed> $config
     * @param array<string, array<string, string>> $argumentMap
     */
    private static function validateCommonKeys(
        string $name,
        array $config,
        array $argumentMap,
        ValidationResult $result
    ): void {
        // Only validate if the key exists in config but NOT already in the ARGUMENT_MAP
        if (array_key_exists('paths', $config) && !array_key_exists('paths', $argumentMap)) {
            if (!is_array($config['paths'])) {
                $result->addWarning("Job '$name': key 'paths' expects an array.");
            }
        }

        if (array_key_exists('rules', $config) && !array_key_exists('rules', $argumentMap)) {
            if (!is_string($config['rules'])) {
                $result->addWarning("Job '$name': key 'rules' expects a string.");
            }
        }
    }

    /**
     * Validate keys for the two types with no ARGUMENT_MAP — `custom` and
     * `script`. validateArguments() short-circuits on an empty map, so these
     * types need their own known-key list; routing both through
     * {@see reportUnknownAndCliOnlyJobKeys()} keeps a single implementation of
     * the unknown-key / CLI-only distinction for every type.
     *
     * `script` is the executable-plus-arguments type: it understands neither
     * `script` (that is `custom`) nor `re-stage` (only the fixers re-stage).
     *
     * @param array<string, mixed> $config
     */
    private static function validateMapLessJobKeys(
        string $name,
        string $type,
        array $config,
        ValidationResult $result
    ): void {
        $sharedKeys = ['executable-path', 'other-arguments', 'ignore-errors-on-exit', 'fail-fast', 'paths', 'accelerable', 'execution', 'executable-prefix', 'cores', 'warn-after', 'fail-after', 'timeout', 'memory', 'junit'];
        $knownKeys = $type === 'custom'
            ? array_merge(['script', 're-stage'], $sharedKeys)
            : $sharedKeys;

        self::reportUnknownAndCliOnlyJobKeys($name, $type, $config, $knownKeys, $result);
        self::validateJunitKey($name, $config, $result);
    }

    /**
     * `junit` is the file `flow --repeat` reads after each pass (FEAT-25). A
     * value that is not a usable path is ignored at run time, so say so here.
     * When the tool is also told to write `log-junit` somewhere else, the file
     * `--repeat` reads is not the one the tool writes: every pass would come
     * back as "junit file was not written".
     *
     * @param array<string, mixed> $config
     */
    private static function validateJunitKey(string $name, array $config, ValidationResult $result): void
    {
        if (!array_key_exists('junit', $config)) {
            return;
        }
        $junit = $config['junit'];
        if (!is_string($junit) || $junit === '') {
            $result->addWarning("Job '$name': key 'junit' expects a non-empty string (the path of a junit XML file).");
            return;
        }
        $logJunit = $config['log-junit'] ?? null;
        if (is_string($logJunit) && $logJunit !== '' && $logJunit !== $junit) {
            $result->addWarning(
                "Job '$name': 'junit' ($junit) differs from 'log-junit' ($logJunit); "
                . "flow --repeat reads '$junit', but the tool writes '$logJunit'."
            );
        }
    }

    /**
     * Report unknown job keys (with did-you-mean suggestion) and CLI-only
     * keys (`files`, `files-from`, `exclude-pattern`) as hard errors.
     * Extracted from validateArguments() to keep its NPath complexity
     * below the project threshold.
     *
     * @param array<string, mixed> $config
     * @param string[] $knownKeys
     */
    private static function reportUnknownAndCliOnlyJobKeys(
        string $name,
        string $type,
        array $config,
        array $knownKeys,
        ValidationResult $result
    ): void {
        $cliOnlyKeys = ['files', 'files-from', 'exclude-pattern'];
        foreach (array_keys($config) as $key) {
            if (in_array($key, $cliOnlyKeys, true)) {
                $result->addError(
                    "Job '$name': key '$key' is CLI-only and cannot be declared in jobs. "
                    . "Use --$key on the command line instead."
                );
                continue;
            }
            if (!in_array($key, $knownKeys, true)) {
                $suggestion = KeySuggestion::suggestionFor((string) $key, $knownKeys);
                $result->addWarning("Job '$name': unknown key '$key' for type '$type'.{$suggestion}");
            }
        }
    }

    /**
     * Whether this job supports fast mode (path filtering with staged files).
     * Explicit 'accelerable' in config takes precedence; otherwise uses the type's default.
     */
    public function isAccelerable(JobRegistry $jobRegistry): bool
    {
        if (array_key_exists('accelerable', $this->config)) {
            return (bool) $this->config['accelerable'];
        }

        return $jobRegistry->isAccelerable($this->type);
    }

    /**
     * Return a new instance with the given paths (immutable).
     *
     * @param string[] $paths
     */
    public function withPaths(array $paths): self
    {
        $newConfig = $this->config;
        $newConfig['paths'] = $paths;

        return new self($this->name, $this->type, $newConfig);
    }

    /**
     * Return a new instance whose paths are the files the run narrowed the
     * job down to (`--files`, `--fast*`, a hook event). Unlike the paths of
     * the configuration file, which are the user's own text for the shell,
     * these names come from outside and enter the command line quoted.
     *
     * @param string[] $files
     */
    public function withInputFiles(array $files): self
    {
        $narrowed = $this->withPaths($files);
        $narrowed->pathsAreInputFiles = true;

        return $narrowed;
    }

    public function pathsAreInputFiles(): bool
    {
        return $this->pathsAreInputFiles;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    /** @return string[] */
    public function getPaths(): array
    {
        return $this->config['paths'] ?? [];
    }

    public function getExecution(): ?string
    {
        return $this->config['execution'] ?? null;
    }

    /**
     * Declared `cores: N` keyword (without inferring from native flags).
     * Returns null when absent or invalid; cross-flow validators use this
     * to check whether a job's reservation exceeds any flow's `processes`
     * budget before runtime.
     */
    public function getCores(): ?int
    {
        $value = $this->config['cores'] ?? null;
        return is_int($value) && $value > 0 ? $value : null;
    }

    public function getWarnAfter(): ?int
    {
        $value = $this->config['warn-after'] ?? null;
        return is_int($value) && $value > 0 ? $value : null;
    }

    public function getFailAfter(): ?int
    {
        $value = $this->config['fail-after'] ?? null;
        return is_int($value) && $value > 0 ? $value : null;
    }

    public function hasThreshold(): bool
    {
        return $this->getWarnAfter() !== null || $this->getFailAfter() !== null;
    }

    /**
     * Resolve the per-job memory threshold from the raw config. Returns null
     * when 'memory' is absent or the value cannot be parsed as a valid
     * threshold. Errors are NOT collected here — they are emitted at parse
     * time by validateMemoryKey().
     */
    public function getMemoryThreshold(): ?MemoryThreshold
    {
        if (!array_key_exists(MemoryThreshold::KEY, $this->config)) {
            return null;
        }

        $value = $this->config[MemoryThreshold::KEY];

        if (is_int($value) && $value > 0) {
            return MemoryThreshold::fromInt($value);
        }

        if (is_array($value)) {
            return MemoryThreshold::fromArray($value, new ValidationResult(), $this->name);
        }

        return null;
    }

    /**
     * Scheduler reservation in MB. Equals the integer value when 'memory' is
     * declared in short form; null when declared in extended form or absent.
     */
    public function getMemoryReserve(): ?int
    {
        $threshold = $this->getMemoryThreshold();
        return $threshold !== null ? $threshold->getReserve() : null;
    }

    public function hasMemoryThreshold(): bool
    {
        return $this->getMemoryThreshold() !== null;
    }
}
