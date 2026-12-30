<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * Factor table C (FEAT-16): config-time validation of `commit-msg` jobs —
 * rejected keys (REQ-009), preset (REQ-011), rules and per-rule values
 * (REQ-010..013). Errors fail `conf:check` (exit 1); warnings do not.
 */
class JobConfigurationCommitMsgTest extends UnitTestCase
{
    private JobRegistry $jobRegistry;

    protected function setUp(): void
    {
        $this->jobRegistry = new JobRegistry();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function validate(array $config): ValidationResult
    {
        $result = new ValidationResult();
        JobConfiguration::fromArray('commit-format', $config, $result, $this->jobRegistry);
        return $result;
    }

    /** @test */
    public function preset_only_is_valid(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'preset' => 'conventional-commits']);

        $this->assertFalse($result->hasErrors(), implode(' | ', $result->getErrors()));
    }

    /** @test */
    public function rules_only_is_valid(): void
    {
        $result = $this->validate([
            'type'  => 'commit-msg',
            'rules' => [
                'pattern'         => '/^(feat|fix) \([\w-]+\) [A-Z]+-\d+ .+/',
                'pattern-message' => 'tipo (equipo) ID título',
                'min-length'      => 10,
                'merge-allowed'   => true,
            ],
        ]);

        $this->assertFalse($result->hasErrors(), implode(' | ', $result->getErrors()));
    }

    /** @test */
    public function preset_and_rules_override_is_valid(): void
    {
        $result = $this->validate([
            'type'   => 'commit-msg',
            'preset' => 'conventional-commits',
            'rules'  => ['max-length' => 120, 'subject-case' => null],
        ]);

        $this->assertFalse($result->hasErrors(), implode(' | ', $result->getErrors()));
    }

    /** @test */
    public function warn_after_and_fail_after_are_allowed(): void
    {
        $result = $this->validate([
            'type'        => 'commit-msg',
            'preset'      => 'conventional-commits',
            'warn-after'  => 1,
            'fail-after'  => 2,
        ]);

        $this->assertFalse($result->hasErrors(), implode(' | ', $result->getErrors()));
    }

    /**
     * @test
     * @dataProvider rejectedKeys
     *
     * @param mixed $value
     */
    public function rejected_key_is_not_applicable(string $key, $value): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'preset' => 'conventional-commits', $key => $value]);

        $this->assertTrue($result->hasErrors());
        $this->assertContains(
            "Job 'commit-format': key '$key' is not applicable to type 'commit-msg'.",
            $result->getErrors()
        );
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function rejectedKeys(): array
    {
        return [
            'paths'             => ['paths', ['src']],
            'executable-path'   => ['executable-path', 'vendor/bin/x'],
            'other-arguments'   => ['other-arguments', '--foo'],
            'accelerable'       => ['accelerable', true],
            'execution'         => ['execution', 'full'],
            'executable-prefix' => ['executable-prefix', 'php'],
            'cores'             => ['cores', 4],
            'memory'            => ['memory', 2000],
            'time-budget'       => ['time-budget', ['warn-after' => 5]],
        ];
    }

    /** @test */
    public function unknown_preset_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'preset' => 'gitmoji']);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): unknown preset 'gitmoji'. Available: 'conventional-commits'.",
            $result->getErrors()
        );
    }

    /** @test */
    public function invalid_regex_pattern_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['pattern' => '/[invalid']]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): rule 'pattern' is not a valid regular expression.",
            $result->getErrors()
        );
    }

    /** @test Checking the pattern does not leak the warning `preg_match` raises on it. */
    public function an_invalid_regex_pattern_raises_no_php_warning(): void
    {
        error_clear_last();

        $this->validate(['type' => 'commit-msg', 'rules' => ['pattern' => '/[invalid']]);

        $this->assertNull(error_get_last());
    }

    /** @test The error handler that silences `preg_match` is put back afterwards. */
    public function checking_the_pattern_leaves_the_error_handler_as_it_found_it(): void
    {
        $mine = static function (): bool {
            return true;
        };
        set_error_handler($mine);

        try {
            $this->validate(['type' => 'commit-msg', 'rules' => ['pattern' => '/[invalid']]);
            $current = set_error_handler(null);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }

        $this->assertSame($mine, $current);
    }

    /** @test */
    public function min_not_less_than_max_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['min-length' => 50, 'max-length' => 20]]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): 'min-length' (50) must be less than 'max-length' (20).",
            $result->getErrors()
        );
    }

    /** @test */
    public function non_positive_length_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['min-length' => 0]]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): rule 'min-length' must be a positive integer.",
            $result->getErrors()
        );
    }

    /** @test A length that is not an integer is reported once, as any other invalid length. */
    public function non_integer_length_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['min-length' => 'ten']]);

        $this->assertSame(
            ["Job 'commit-format' (commit-msg): rule 'min-length' must be a positive integer."],
            $result->getErrors()
        );
    }

    /** @test Boundary: length of exactly 1 is valid (kills the `< 1` → `<= 1` mutant). */
    public function length_of_one_is_valid(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['min-length' => 1]]);

        $this->assertFalse($result->hasErrors(), implode(' | ', $result->getErrors()));
    }

    /** @test Boundary: min == max must error (kills the `>=` → `>` mutant). */
    public function equal_min_and_max_length_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['min-length' => 20, 'max-length' => 20]]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): 'min-length' (20) must be less than 'max-length' (20).",
            $result->getErrors()
        );
    }

    /** @test */
    public function invalid_subject_case_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['subject-case' => 'uppercase']]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): rule 'subject-case' must be one of 'lowercase', 'sentence' or null.",
            $result->getErrors()
        );
    }

    /** @test */
    public function non_boolean_flag_rule_is_an_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['merge-allowed' => 'yes']]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): rule 'merge-allowed' must be a boolean.",
            $result->getErrors()
        );
    }

    /** @test */
    public function unknown_rule_is_a_warning_not_error(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['body-length' => 72]]);

        $this->assertFalse($result->hasErrors());
        $this->assertContains("Job 'commit-format' (commit-msg): unknown rule 'body-length'.", $result->getWarnings());
    }

    /** @test */
    public function pattern_message_without_pattern_is_a_warning(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => ['pattern-message' => 'orphan']]);

        $this->assertFalse($result->hasErrors());
        $this->assertContains(
            "Job 'commit-format' (commit-msg): 'pattern-message' is ignored without 'pattern'.",
            $result->getWarnings()
        );
    }

    /** @test */
    public function rules_must_be_an_array(): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => 'conventional']);

        $this->assertContains("Job 'commit-format' (commit-msg): 'rules' must be an array.", $result->getErrors());
    }

    /**
     * Each boolean-flag rule must be validated. The existing test only covered
     * `merge-allowed`; this pins every entry of the `['forbid-trailing-period',
     * 'forbid-empty', 'merge-allowed']` list so removing any one (ArrayItemRemoval
     * L369) is caught — that key would otherwise silently skip its bool check.
     *
     * @test
     * @dataProvider booleanFlagKeys
     */
    public function non_boolean_value_for_each_flag_rule_is_an_error(string $key): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => [$key => 'yes']]);

        $this->assertContains(
            "Job 'commit-format' (commit-msg): rule '$key' must be a boolean.",
            $result->getErrors()
        );
    }

    /** @return array<string, array{0: string}> */
    public function booleanFlagKeys(): array
    {
        return [
            'forbid-trailing-period' => ['forbid-trailing-period'],
            'forbid-empty'           => ['forbid-empty'],
            'merge-allowed'          => ['merge-allowed'],
        ];
    }

    /**
     * `pattern-message` WITH `pattern` must NOT warn. Pins the other side of the
     * `&&` guard (LogicalAnd L365): mutating it to `||` would warn even when the
     * pattern is present.
     *
     * @test
     */
    public function pattern_message_with_pattern_is_not_a_warning(): void
    {
        $result = $this->validate([
            'type'  => 'commit-msg',
            'rules' => ['pattern' => '/^\w+/', 'pattern-message' => 'Use a word'],
        ]);

        $this->assertNotContains(
            "Job 'commit-format' (commit-msg): 'pattern-message' is ignored without 'pattern'.",
            $result->getWarnings()
        );
    }

    /**
     * Every known rule key must NOT be reported as unknown. Pins each entry of
     * the `$known` list (ArrayItemRemoval L330) — dropping one would make that
     * legitimate key warn as "unknown rule".
     *
     * @test
     * @dataProvider knownRuleKeys
     * @param mixed $value
     */
    public function known_rule_key_is_not_reported_as_unknown(string $key, $value): void
    {
        $result = $this->validate(['type' => 'commit-msg', 'rules' => [$key => $value]]);

        $unknownWarnings = array_values(array_filter(
            $result->getWarnings(),
            static function (string $warning) use ($key): bool {
                return strpos($warning, "unknown rule '$key'") !== false;
            }
        ));
        $this->assertSame([], $unknownWarnings);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public function knownRuleKeys(): array
    {
        return [
            'min-length'             => ['min-length', 5],
            'max-length'             => ['max-length', 50],
            'pattern'                => ['pattern', '/^\w+/'],
            'pattern-message'        => ['pattern-message', 'msg'],
            'forbid-trailing-period' => ['forbid-trailing-period', true],
            'subject-case'           => ['subject-case', 'lowercase'],
            'forbid-empty'           => ['forbid-empty', true],
            'merge-allowed'          => ['merge-allowed', true],
        ];
    }

    /**
     * AVL boundary of the `warn-after < fail-after` invariant (REQ-014) at
     * the commit-msg validation site (JobConfiguration:302) — a DIFFERENT
     * code path from the generic per-job validator covered in
     * JobConfigurationTest. Kills the two escaped NotIdentical mutants on
     * the null-guards of that condition (with either guard inverted the
     * error never fires). A threshold declared alone has nothing to be
     * compared with: null is the key left out.
     *
     * @test
     * @dataProvider warnFailBoundaryCases
     * @param string[] $expectedErrors
     */
    public function warn_after_must_be_less_than_fail_after(?int $warnAfter, ?int $failAfter, array $expectedErrors): void
    {
        $result = $this->validate(array_filter([
            'type'       => 'commit-msg',
            'warn-after' => $warnAfter,
            'fail-after' => $failAfter,
        ], static function ($value): bool {
            return $value !== null;
        }));

        $this->assertSame($expectedErrors, $result->getErrors());
    }

    /** @return array<string, array{0: ?int, 1: ?int, 2: string[]}> */
    public function warnFailBoundaryCases(): array
    {
        return [
            'only warn-after (valid)' => [60, null, []],
            'only fail-after (valid)' => [null, 60, []],
            'warn < fail (valid)' => [59, 60, []],
            'warn == fail (boundary, error)' => [
                60,
                60,
                ["Job 'commit-format': 'warn-after' (60) must be less than 'fail-after' (60)."],
            ],
            'warn > fail (error)' => [
                61,
                60,
                ["Job 'commit-format': 'warn-after' (61) must be less than 'fail-after' (60)."],
            ],
        ];
    }
}
