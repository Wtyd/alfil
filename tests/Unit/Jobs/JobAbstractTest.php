<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Jobs\CommitMsgJob;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Jobs\JobAbstract;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Jobs\ParallelLintJob;
use Wtyd\Alfil\Jobs\PestJob;
use Wtyd\Alfil\Jobs\ParatestJob;
use Wtyd\Alfil\Jobs\PhpcbfJob;
use Wtyd\Alfil\Jobs\PhpcpdJob;
use Wtyd\Alfil\Jobs\PhpCsFixerJob;
use Wtyd\Alfil\Jobs\PhpcsJob;
use Wtyd\Alfil\Jobs\PhpmdJob;
use Wtyd\Alfil\Jobs\PhpstanJob;
use Wtyd\Alfil\Jobs\PhpunitJob;
use Wtyd\Alfil\Jobs\PsalmJob;
use Wtyd\Alfil\Jobs\RectorJob;
use Wtyd\Alfil\Jobs\ScriptJob;

/**
 * Direct coverage for JobAbstract logic that was only exercised indirectly.
 */
class JobAbstractTest extends UnitTestCase
{
    /** @test */
    public function repeat_type_wraps_scalar_value_into_single_iteration()
    {
        // Mutant L187: removing `(array)` cast → foreach on scalar produces empty output.
        // Passing a scalar (not an array) to a repeat-type argument must still produce one flag.
        $job = new ParallelLintJob(new JobConfiguration('lint', 'parallel-lint', [
            'exclude' => 'vendor',
            'paths'   => ['./'],
        ]));

        $command = $job->buildCommand();

        $this->assertStringContainsString('--exclude vendor', $command);
        $this->assertStringEndsWith('./', $command);
    }

    /** @test */
    public function repeat_type_produces_one_flag_per_array_item()
    {
        $job = new ParallelLintJob(new JobConfiguration('lint', 'parallel-lint', [
            'exclude' => ['vendor', 'tools', 'node_modules'],
            'paths'   => ['./'],
        ]));

        $command = $job->buildCommand();

        $this->assertSame(3, substr_count($command, '--exclude '));
        $this->assertStringContainsString('--exclude vendor', $command);
        $this->assertStringContainsString('--exclude tools', $command);
        $this->assertStringContainsString('--exclude node_modules', $command);
    }

    /** @test */
    public function configured_paths_returns_explicit_array()
    {
        // Mutant L216: swapping `$this->args['paths'] ?? []` → always returns [].
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src', 'app'],
        ]));

        $this->assertSame(['src', 'app'], $job->getConfiguredPaths());
    }

    /** @test */
    public function configured_paths_returns_empty_array_when_not_set()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', []));

        $this->assertSame([], $job->getConfiguredPaths());
    }

    /** @test */
    public function is_empty_guard_keeps_boolean_false_flags_off_and_boolean_true_flags_on()
    {
        // Mutants around the isEmpty() guard and the empty() call:
        // `empty(false)` is true, so without the `is_bool` short-circuit the `no-progress => false` arg
        // would be kept or dropped inconsistently depending on the mutation. The boolean branch must
        // stay in sync: false → flag absent, true → flag present.
        $jobFalse = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'no-progress' => false,
            'paths'       => ['src'],
        ]));
        $jobTrue = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'no-progress' => true,
            'paths'       => ['src'],
        ]));

        $this->assertStringNotContainsString('--no-progress', $jobFalse->buildCommand());
        $this->assertStringContainsString('--no-progress', $jobTrue->buildCommand());
    }

    /** @test */
    public function name_type_and_display_name_are_exposed_verbatim()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]));

        $this->assertSame('phpstan_src', $job->getName());
        $this->assertSame('phpstan', $job->getType());
        $this->assertSame('phpstan_src', $job->getDisplayName());
    }

    /**
     * BUG-23 regression net: `getDisplayName()` must return the job key for every Job type,
     * not the executable. A `script`-typed override historically returned `$this->executable`,
     * making two parallel jobs with the same executable indistinguishable in OK/KO/SKIP logs.
     * Parametrized so adding a new Job type without inheriting the parent behaviour breaks here.
     *
     * @test
     * @dataProvider allJobClassesProvider
     */
    public function display_name_returns_job_key_for_every_job_type(
        string $jobClass,
        string $jobType
    ): void {
        $config = new JobConfiguration(
            "{$jobType}_shard_a",
            $jobType,
            [
                'executable-path' => './run-tests',
                'script'          => 'true',
                'paths'           => ['src'],
            ]
        );

        $job = new $jobClass($config);

        $this->assertSame("{$jobType}_shard_a", $job->getDisplayName());
    }

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function allJobClassesProvider(): array
    {
        return [
            'phpstan'       => [PhpstanJob::class, 'phpstan'],
            'phpmd'         => [PhpmdJob::class, 'phpmd'],
            'phpcs'         => [PhpcsJob::class, 'phpcs'],
            'phpcbf'        => [PhpcbfJob::class, 'phpcbf'],
            'phpunit'       => [PhpunitJob::class, 'phpunit'],
            'paratest'      => [ParatestJob::class, 'paratest'],
            'psalm'         => [PsalmJob::class, 'psalm'],
            'parallel-lint' => [ParallelLintJob::class, 'parallel-lint'],
            'phpcpd'        => [PhpcpdJob::class, 'phpcpd'],
            'php-cs-fixer'  => [PhpCsFixerJob::class, 'php-cs-fixer'],
            'rector'        => [RectorJob::class, 'rector'],
            'script'        => [ScriptJob::class, 'script'],
            'custom'        => [CustomJob::class, 'custom'],
        ];
    }

    /** @test */
    public function ignore_errors_and_fail_fast_default_to_false()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]));

        $this->assertFalse($job->isIgnoreErrorsOnExit());
        $this->assertFalse($job->isFailFast());
    }

    /** @test */
    public function executable_prefix_joins_with_single_space_before_executable()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));
        $job->applyExecutablePrefix('docker exec -i app');

        $this->assertStringStartsWith('docker exec -i app vendor/bin/phpstan analyse ', $job->buildCommand());
    }

    /** @test */
    public function cli_extra_arguments_append_with_leading_space()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'executable-path' => 'vendor/bin/phpstan',
            'paths'          => ['src'],
        ]));
        $job->applyCliExtraArguments('--memory-limit=2G');

        $command = $job->buildCommand();

        $this->assertStringContainsString(' --memory-limit=2G ', $command . ' ');
        $this->assertStringEndsWith('src', $command);
    }

    /** @test */
    public function get_cache_paths_defaults_to_empty_on_base_class()
    {
        // PhpcpdJob inherits JobAbstract::getCachePaths() unchanged.
        $job = new \Wtyd\Alfil\Jobs\PhpcpdJob(new JobConfiguration('cpd', 'phpcpd', ['paths' => ['./']]));

        $this->assertSame([], $job->getCachePaths());
    }

    /** @test */
    public function get_thread_capability_defaults_to_null_on_base_class()
    {
        // ScriptJob inherits JobAbstract::getThreadCapability() default (null).
        $job = new \Wtyd\Alfil\Jobs\ScriptJob(new JobConfiguration('x', 'script', ['executable-path' => 'echo']));

        $this->assertNull($job->getThreadCapability());
    }

    /** @test */
    public function supports_structured_output_defaults_to_false_on_base_class()
    {
        $job = new \Wtyd\Alfil\Jobs\ScriptJob(new JobConfiguration('x', 'script', ['executable-path' => 'echo']));

        $this->assertFalse($job->supportsStructuredOutput());
        $this->assertFalse($job->applyStructuredOutputFormat());
    }

    /** @test */
    public function is_fix_applied_defaults_to_false_on_base_class()
    {
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', ['paths' => ['src']]));

        $this->assertFalse($job->isFixApplied(0));
        $this->assertFalse($job->isFixApplied(1));
    }


    /** @test */
    public function extract_positive_int_returns_null_for_string_value()
    {
        // Kills LogicalAnd `&&` -> `||` mutant on
        // `is_int($value) && $value >= 1` at line 92. With `||`, a
        // string like '5' would pass `>= 1` (PHP coercion) and return
        // the string — but the function is typed `?int`, so under
        // strict_types it would TypeError.
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
            'warn-after' => '5',
        ]));

        $this->assertNull($job->getWarnAfter());
    }

    /** @test */
    public function extract_positive_int_accepts_value_at_minimum_boundary()
    {
        // Pin the boundary `>= 1` (line 92): exactly 1 must be accepted.
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
            'warn-after' => 1,
        ]));

        $this->assertSame(1, $job->getWarnAfter());
    }

    /** @test */
    public function extract_cores_override_returns_null_for_string_value()
    {
        // Kills LogicalAnd `&&` -> `||` mutant on
        // `is_int($cores) && $cores >= 1` at line 106.
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
            'cores' => '4',
        ]));

        $this->assertNull($job->getCoresOverride());
    }

    /** @test */
    public function extract_cores_override_accepts_value_at_minimum_boundary()
    {
        // Kills GreaterThanOrEqualTo `>=` -> `>` boundary at line 106.
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
            'cores' => 1,
        ]));

        $this->assertSame(1, $job->getCoresOverride());
    }

    /**
     * @test
     * Kills JobAbstract:292 ConcatOperandRemoval (`static::class . '::SUPPORTS_FAST'`
     * → `static::class`) and JobAbstract:293 LogicalAndSingleSubExprNegation
     * (`defined($constant) && (bool) constant($constant)` → `!defined($constant)
     * && (bool) constant($constant)`).
     *
     * The instance method `JobAbstract::isAccelerable()` is otherwise covered
     * only via JobRegistry, which uses a different code path
     * (`defined("$class::SUPPORTS_FAST") && $class::SUPPORTS_FAST`) and never
     * triggers the runtime concat / late-static binding inside the abstract.
     *
     * With M292 the constant name becomes the class FQN, defined() returns
     * false (classes aren't constants), and isAccelerable returns false even
     * for a SUPPORTS_FAST=true subclass. With M293 the negation flips the
     * defined() guard to true only when the constant is MISSING — also
     * dropping the result to false for SUPPORTS_FAST=true subclasses.
     */
    public function isAccelerable_resolves_supports_fast_constant_on_subclass()
    {
        $accelerable = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths' => ['src'],
        ]));
        $nonAccelerable = new CustomJob(new JobConfiguration('script_only', 'custom', [
            'script' => 'echo hi',
        ]));

        $this->assertTrue(
            $accelerable->isAccelerable(),
            'PhpstanJob::SUPPORTS_FAST=true must surface through isAccelerable()'
        );
        $this->assertFalse(
            $nonAccelerable->isAccelerable(),
            'CustomJob::SUPPORTS_FAST=false must surface as not accelerable'
        );
    }

    /**
     * @test
     * Kills the explicit `accelerable` argument override path. The args-based
     * branch short-circuits the constant lookup, so the test must drive both
     * directions on a class whose SUPPORTS_FAST const says the OPPOSITE — the
     * arg has to actually win.
     */
    public function isAccelerable_explicit_arg_overrides_supports_fast_constant()
    {
        $forcedOff = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths'       => ['src'],
            'accelerable' => false,
        ]));
        $forcedOn = new CustomJob(new JobConfiguration('forced', 'custom', [
            'script'      => 'echo hi',
            'accelerable' => true,
        ]));

        $this->assertFalse($forcedOff->isAccelerable(), 'accelerable=false must override SUPPORTS_FAST=true');
        $this->assertTrue($forcedOn->isAccelerable(), 'accelerable=true must override SUPPORTS_FAST=false');
    }

    /** @test */
    public function getCoresOverride_promotes_phpcs_parallel_when_cores_absent()
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'    => ['src'],
            'parallel' => 4,
        ]));

        $this->assertSame(4, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_promotes_phpcbf_parallel_through_inheritance()
    {
        // PhpcbfJob extends PhpcsJob and inherits the controllable
        // 'parallel' capability. The promotion path must reach phpcbf
        // by inheritance — pinning this guards against a future override
        // of getThreadCapability in PhpcbfJob that breaks the symmetry.
        $job = new PhpcbfJob(new JobConfiguration('phpcbf_src', 'phpcbf', [
            'paths'    => ['src'],
            'parallel' => 5,
        ]));

        $this->assertSame(5, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_promotes_psalm_threads_when_cores_absent()
    {
        $job = new PsalmJob(new JobConfiguration('psalm_src', 'psalm', [
            'paths'   => ['src'],
            'threads' => 3,
        ]));

        $this->assertSame(3, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_promotes_parallel_lint_jobs_when_cores_absent()
    {
        $job = new ParallelLintJob(new JobConfiguration('lint', 'parallel-lint', [
            'paths' => ['./'],
            'jobs'  => 6,
        ]));

        $this->assertSame(6, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_promotes_paratest_processes_when_cores_absent()
    {
        $job = new ParatestJob(new JobConfiguration('paratest', 'paratest', [
            'processes' => 8,
        ]));

        $this->assertSame(8, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_returns_explicit_cores_when_both_native_and_cores_set()
    {
        // cores wins over the native flag — already true; this test pins the
        // contract so the new "promote native" path doesn't accidentally
        // overwrite the explicit cores value.
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'    => ['src'],
            'parallel' => 4,
            'cores'    => 2,
        ]));

        $this->assertSame(2, $job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_returns_null_when_native_flag_value_is_invalid()
    {
        // The promoted value must pass the same is_int && >=1 guard as
        // explicit cores. A string like '4' is rejected.
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'    => ['src'],
            'parallel' => '4',
        ]));

        $this->assertNull($job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_does_not_promote_for_uncontrollable_tools()
    {
        // phpstan has a ThreadCapability but it is uncontrollable
        // (workers come from .neon, no CLI flag). No native flag exists in
        // its ARGUMENT_MAP, so there is nothing to promote — the override
        // stays null when 'cores' is absent.
        $job = new PhpstanJob(new JobConfiguration('phpstan_src', 'phpstan', [
            'paths'  => ['src'],
            'config' => 'qa/phpstan.neon',
        ]));

        $this->assertNull($job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_does_not_promote_for_single_threaded_tools()
    {
        // phpmd has no ThreadCapability at all. Nothing to promote.
        $job = new PhpmdJob(new JobConfiguration('phpmd_src', 'phpmd', [
            'paths' => ['src'],
            'rules' => 'cleancode',
        ]));

        $this->assertNull($job->getCoresOverride());
    }

    /** @test */
    public function getCoresOverride_does_not_promote_for_custom_jobs()
    {
        // CustomJob has no ThreadCapability by default. The user must declare
        // 'cores' explicitly if they want budget reservation.
        $job = new CustomJob(new JobConfiguration('eslint', 'custom', [
            'script' => 'npx eslint src/',
        ]));

        $this->assertNull($job->getCoresOverride());
    }

    /**
     * @test
     *
     * Boundary: native thread arg = 1 must be promoted to a coresOverride
     * of 1 (the minimum positive integer). The mutant `> 1` would reject
     * 1 and return null, leaving the budget allocator without an override
     * for jobs that DO declare parallel:1 explicitly.
     */
    public function getCoresOverride_accepts_value_one_at_boundary(): void
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'    => ['src'],
            'parallel' => 1,
        ]));

        $this->assertSame(1, $job->getCoresOverride(), 'value=1 must be a valid override');
    }

    /**
     * Companion: value=0 must STILL be rejected (no override) — kills the
     * other side of the boundary (`>= 1` ⇒ 0 rejected).
     *
     * @test
     */
    public function getCoresOverride_rejects_value_zero_at_boundary(): void
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'    => ['src'],
            'parallel' => 0,
        ]));

        $this->assertNull($job->getCoresOverride(), 'value=0 must NOT be a valid override');
    }

    /**
     * @test
     *
     * In strict_types mode, the return type `bool` rejects a string return
     * value with TypeError. The cast guarantees the args value (which the
     * configuration loader may not have coerced) is always returned as a
     * bool. Drive with a non-bool truthy string.
     */
    public function isAccelerable_casts_non_bool_args_value_to_bool(): void
    {
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'       => ['src'],
            'accelerable' => 'yes', // non-bool truthy
        ]));

        $this->assertTrue($job->isAccelerable(), 'truthy non-bool must return true via cast');

        $jobFalsy = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', [
            'paths'       => ['src'],
            'accelerable' => 0, // non-bool falsy
        ]));

        $this->assertFalse($jobFalsy->isAccelerable(), 'falsy non-bool must return false via cast');
    }

    /**
     * @test
     *
     * The isEmpty() helper has a special-case contract: booleans are NEVER
     * empty (false is a valid, intentional flag value). With IfNegation,
     * a non-bool empty value (e.g. '') would short-circuit to `return false`
     * instead of falling through to empty(). With ReturnRemoval, a literal
     * `false` would fall through to empty(false)=true and be misclassified
     * as empty.
     */
    public function isEmpty_treats_booleans_as_never_empty(): void
    {
        // Use any JobAbstract subclass to access the private isEmpty via Reflection.
        $job = new PhpcsJob(new JobConfiguration('phpcs_src', 'phpcs', ['paths' => ['src']]));
        $ref = new \ReflectionMethod($job, 'isEmpty');
        $ref->setAccessible(true);

        // booleans → never empty (kills ReturnRemoval).
        $this->assertFalse($ref->invoke($job, false), 'literal false must NOT be classified as empty');
        $this->assertFalse($ref->invoke($job, true), 'literal true must NOT be classified as empty');

        // Empty string → IS empty (kills IfNegation: with the negated guard,
        // a non-bool empty value would erroneously short-circuit to `false`).
        $this->assertTrue($ref->invoke($job, ''), 'empty string must be classified as empty');
        $this->assertTrue($ref->invoke($job, []), 'empty array must be classified as empty');

        // Non-empty non-bool → not empty.
        $this->assertFalse($ref->invoke($job, 'value'), 'non-empty string is not empty');
    }

    /**
     * Cross-type contract behind the scoped re-stage (3.7): mayApplyFixes()
     * is the flag FlowExecutor::captureStagedBaseline reads to snapshot the
     * index before running. A fixer losing it re-stages the whole index
     * (committing edits the author left unstaged); a checker gaining it pays
     * a snapshot for nothing. Walks the FULL job catalog so a new type wired
     * without deciding this contract fails its row here.
     *
     * @test
     * @dataProvider mayApplyFixesContractProvider
     */
    public function may_apply_fixes_matches_the_fixer_contract_per_job_type(JobAbstract $job, bool $expected): void
    {
        $this->assertSame($expected, $job->mayApplyFixes());
    }

    /** @return array<string, array{0: JobAbstract, 1: bool}> */
    public function mayApplyFixesContractProvider(): array
    {
        return [
            // Fixers — must snapshot the staged baseline.
            'phpcbf (fixer)'                => [new PhpcbfJob(new JobConfiguration('j', 'phpcbf', [])), true],
            'php-cs-fixer (fixer)'          => [new PhpCsFixerJob(new JobConfiguration('j', 'php-cs-fixer', [])), true],
            'rector (fixer)'                => [new RectorJob(new JobConfiguration('j', 'rector', [])), true],
            'custom with re-stage (fixer)'  => [new CustomJob(new JobConfiguration('j', 'custom', ['script' => 'true', 're-stage' => true])), true],
            // Checkers — must NOT trigger the baseline snapshot.
            'custom without re-stage'       => [new CustomJob(new JobConfiguration('j', 'custom', ['script' => 'true'])), false],
            'phpcs'                         => [new PhpcsJob(new JobConfiguration('j', 'phpcs', [])), false],
            'phpstan'                       => [new PhpstanJob(new JobConfiguration('j', 'phpstan', [])), false],
            'phpmd'                         => [new PhpmdJob(new JobConfiguration('j', 'phpmd', [])), false],
            'phpcpd'                        => [new PhpcpdJob(new JobConfiguration('j', 'phpcpd', [])), false],
            'phpunit'                       => [new PhpunitJob(new JobConfiguration('j', 'phpunit', [])), false],
            'paratest'                      => [new ParatestJob(new JobConfiguration('j', 'paratest', [])), false],
            'pest'                          => [new PestJob(new JobConfiguration('j', 'pest', [])), false],
            'psalm'                         => [new PsalmJob(new JobConfiguration('j', 'psalm', [])), false],
            'parallel-lint'                 => [new ParallelLintJob(new JobConfiguration('j', 'parallel-lint', [])), false],
            'script'                        => [new ScriptJob(new JobConfiguration('j', 'script', ['executable-path' => 'true'])), false],
            'commit-msg'                    => [new CommitMsgJob(new JobConfiguration('j', 'commit-msg', [])), false],
        ];
    }

    /**
     * Table 1 of factors-tools.md. No tool uses these codes for a result: they
     * are the shell's when it cannot run the tool (126) or find it (127), and
     * what is left of one that was killed (137) or ended in a PHP fatal error
     * (255). phpcbf reads its output for the verdict, so what the job printed
     * is a factor too.
     *
     * @test
     * @dataProvider typesThatLaunchATool
     */
    public function a_tool_that_did_not_run_or_died_is_never_a_success(string $type): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration('j', $type, ['executable-path' => 'tool', 'paths' => ['src']]));
        $outputs = [
            'nothing'  => '',
            'an error' => "sh: 1: tool: not found\n",
            'a report' => (string) file_get_contents(__DIR__ . '/fixtures/phpcbf/3-fixed.txt'),
        ];

        $successes = [];
        foreach ([126, 127, 137, 255] as $exitCode) {
            foreach ($outputs as $printed => $output) {
                if ($job->isSuccessfulExit($exitCode, $output)) {
                    $successes[] = "$exitCode, having printed $printed";
                }
            }
        }

        $this->assertSame([], $successes);
    }

    /** @return array<string, array{string}> */
    public function typesThatLaunchATool(): array
    {
        $rows = [];
        // From the registry: a new type has its row. `commit-msg` launches nothing.
        foreach (array_diff((new JobRegistry())->supportedTypes(), ['commit-msg']) as $type) {
            $rows[$type] = [$type];
        }

        return $rows;
    }

    /**
     * Each fixer has its own exit code to say so.
     *
     * @test
     * @dataProvider fixersWithSomethingToFix
     */
    public function a_fixer_that_only_checks_fails_when_there_is_something_to_fix(string $type, string $checkKey, int $exitCode): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration('j', $type, [$checkKey => true, 'paths' => ['src']]));

        $this->assertFalse($job->isSuccessfulExit($exitCode, ''));
    }

    /** @return array<string, array{string, string, int}> */
    public function fixersWithSomethingToFix(): array
    {
        return [
            'php-cs-fixer' => ['php-cs-fixer', 'dry-run', 8],
            'rector'       => ['rector', 'dry-run', 2],
            'pint'         => ['pint', 'test', 1],
        ];
    }

    /**
     * Table C of tests/Unit/Flaky/factors.md: which junit file `flow --repeat`
     * reads for a job.
     *
     * @test
     * @dataProvider junitPathCases
     * @param array<string, mixed> $config
     */
    public function it_resolves_the_junit_file_flow_repeat_reads(string $type, array $config, ?string $expected): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration('j', $type, $config));

        $this->assertSame($expected, $job->getJunitPath());
    }

    /**
     * @return array<string, array{string, array<string, mixed>, ?string}>
     */
    public function junitPathCases(): array
    {
        return [
            'junit on a custom job'                    => ['custom', ['script' => 'true', 'junit' => 'out.xml'], 'out.xml'],
            'junit equal to log-junit'                 => ['phpunit', ['junit' => 'j.xml', 'log-junit' => 'j.xml'], 'j.xml'],
            'junit wins over a different log-junit'    => ['phpunit', ['junit' => 'mine.xml', 'log-junit' => 'tool.xml'], 'mine.xml'],
            'phpunit log-junit is derived'             => ['phpunit', ['log-junit' => 'tool.xml'], 'tool.xml'],
            'paratest log-junit is derived'            => ['paratest', ['log-junit' => 'tool.xml'], 'tool.xml'],
            'phpunit without either'                   => ['phpunit', [], null],
            'custom without junit'                     => ['custom', ['script' => 'true'], null],
            'pest has no log-junit to derive from'     => ['pest', ['log-junit' => 'tool.xml'], null],
            'empty junit falls back to log-junit'      => ['phpunit', ['junit' => '', 'log-junit' => 'tool.xml'], 'tool.xml'],
            'non-string junit is ignored'              => ['custom', ['script' => 'true', 'junit' => ['out.xml']], null],
            'empty log-junit is not a path'            => ['phpunit', ['log-junit' => ''], null],
        ];
    }

    /**
     * @test
     * @dataProvider junitNeverReachesTheCommand
     * @param array<string, mixed> $config
     */
    public function the_junit_key_never_reaches_the_command(string $type, array $config): void
    {
        $job = (new JobRegistry())->create(new JobConfiguration('j', $type, $config));

        $this->assertStringNotContainsString('out.xml', $job->buildCommand());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public function junitNeverReachesTheCommand(): array
    {
        return [
            'custom'  => ['custom', ['script' => 'phpunit', 'junit' => 'out.xml']],
            'phpunit' => ['phpunit', ['junit' => 'out.xml']],
            'pest'    => ['pest', ['junit' => 'out.xml']],
        ];
    }
}
