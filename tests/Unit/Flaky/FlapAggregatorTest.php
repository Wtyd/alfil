<?php

declare(strict_types=1);

namespace Tests\Unit\Flaky;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Flaky\FlapAggregator;
use Wtyd\Alfil\Flaky\FlapReport;
use Wtyd\Alfil\Flaky\JunitReport;

/**
 * Table A of tests/Unit/Flaky/factors.md, row by row. Each pass of the single
 * test `T::t` is written as one token:
 *   g = passed, n = failed, s = skipped, x = absent from a readable file,
 *   ! = the pass's junit file was not written (anomaly).
 */
class FlapAggregatorTest extends UnitTestCase
{
    private const JUNIT = ['suite' => 'junit.xml'];

    private static function junit(string $testcases): JunitReport
    {
        return JunitReport::fromString(
            "<?xml version=\"1.0\"?><testsuites><testsuite name=\"s\">$testcases</testsuite></testsuites>"
        );
    }

    private static function testcase(string $token, string $name = 't'): string
    {
        $children = ['g' => '', 'n' => '<failure/>', 's' => '<skipped/>'][$token];

        return "<testcase classname=\"T\" name=\"$name\">$children</testcase>";
    }

    /**
     * One pass per token; a second test `T::other` is always present so that
     * an `x` pass is a readable file the test is missing from.
     *
     * @return list<array{reports: array<string, JunitReport>, jobs: array<string, string>}>
     */
    private static function passes(string $tokens): array
    {
        $passes = [];
        foreach (str_split($tokens) as $token) {
            if ($token === '!') {
                $report = JunitReport::missing();
            } else {
                $report = self::junit(($token === 'x' ? '' : self::testcase($token)) . self::testcase('g', 'other'));
            }
            $passes[] = ['reports' => ['suite' => $report], 'jobs' => ['suite' => FlapReport::JOB_PASSED]];
        }
        return $passes;
    }

    /**
     * @return array{class: string, green: int, nongreen: int, neutral: int, absent: int}
     */
    private static function row(FlapReport $report, string $test = 'T::t'): array
    {
        foreach ($report->getTests() as $row) {
            if ($row['test'] === $test) {
                return [
                    'class'    => $row['class'],
                    'green'    => $row['green'],
                    'nongreen' => $row['nongreen'],
                    'neutral'  => $row['neutral'],
                    'absent'   => $row['absent'],
                ];
            }
        }
        self::fail("No row for $test");
    }

    /**
     * @test
     * @dataProvider decisionTable
     * @param array{int, int, int, int} $counts green, nongreen, neutral, absent
     */
    public function it_classifies_each_test_by_the_decision_table(string $passes, int $threshold, string $class, array $counts): void
    {
        $report = (new FlapAggregator($threshold))->aggregate('tests', self::JUNIT, self::passes($passes));

        $this->assertSame(
            ['class' => $class, 'green' => $counts[0], 'nongreen' => $counts[1], 'neutral' => $counts[2], 'absent' => $counts[3]],
            self::row($report)
        );
    }

    /**
     * @return array<string, array{string, int, string, array{int, int, int, int}}>
     */
    public function decisionTable(): array
    {
        return [
            // passes, threshold, class, [g, n, s, x]
            'row 1 · always passed'                     => ['ggg', 1, FlapReport::STABLE_PASS, [3, 0, 0, 0]],
            'row 2 · always failed'                     => ['nnn', 1, FlapReport::STABLE_FAIL, [0, 3, 0, 0]],
            'row 3 · mixed, min == threshold'           => ['ggnn', 2, FlapReport::FLAKY, [2, 2, 0, 0]],
            'row 3 · mixed, min > threshold'            => ['gggnnn', 2, FlapReport::FLAKY, [3, 3, 0, 0]],
            'row 3 · mixed, default threshold'          => ['gn', 1, FlapReport::FLAKY, [1, 1, 0, 0]],
            'row 4 · mixed, min < threshold'            => ['gggn', 2, FlapReport::SUSPECT, [3, 1, 0, 0]],
            'row 4 · rarer side is green'               => ['gnnn', 2, FlapReport::SUSPECT, [1, 3, 0, 0]],
            'row 5 · passes and skips'                  => ['gsg', 1, FlapReport::STABLE_PASS_WITH_SKIPS, [2, 0, 1, 0]],
            'row 5 · passes and absences'               => ['gxg', 1, FlapReport::STABLE_PASS_WITH_SKIPS, [2, 0, 0, 1]],
            'row 6 · fails and skips'                   => ['nsn', 1, FlapReport::STABLE_FAIL_WITH_SKIPS, [0, 2, 1, 0]],
            'row 6 · fails and absences'                => ['nxn', 1, FlapReport::STABLE_FAIL_WITH_SKIPS, [0, 2, 0, 1]],
            'row 7 · always skipped'                    => ['sss', 1, FlapReport::ALWAYS_SKIPPED, [0, 0, 3, 0]],
            'row 7 · skipped and absent'                => ['sxs', 1, FlapReport::ALWAYS_SKIPPED, [0, 0, 2, 1]],
            'precedence · mixed beats skips'            => ['gns', 1, FlapReport::FLAKY, [1, 1, 1, 0]],
            'precedence · mixed beats absences'         => ['gnx', 1, FlapReport::FLAKY, [1, 1, 0, 1]],
            'row 9 · unwritten pass is not green'       => ['n!n', 1, FlapReport::STABLE_FAIL, [0, 2, 0, 0]],
            'row 9 · unwritten pass beside a flake'     => ['g!n', 1, FlapReport::FLAKY, [1, 1, 0, 0]],
        ];
    }

    /**
     * I1 of table E, over the whole decision table: what a test's failures
     * count adds up to the passes it failed in.
     *
     * @test
     * @dataProvider decisionTable
     * @param array{int, int, int, int} $counts green, nongreen, neutral, absent
     */
    public function the_failures_of_a_test_add_up_to_the_passes_it_failed_in(string $passes, int $threshold, string $class, array $counts): void
    {
        $report = (new FlapAggregator($threshold))->aggregate('tests', self::JUNIT, self::passes($passes));

        $this->assertSame($counts[1], array_sum(array_column(self::failures($report), 'count')), $class);
    }

    /**
     * G1 of table E. One pass a token:
     *   P = PDOException "Connection refused", Q = the same message under RuntimeException,
     *   A / B = one assertion with two different values, C = another assertion,
     *   N = a failure without type or text, g = passed, s = skipped, ! = junit not written.
     *
     * @test
     * @dataProvider failureGroups
     * @param list<array{type: string, message: string, count: int}> $expected
     */
    public function it_groups_the_failures_of_a_test_across_passes(string $tokens, array $expected): void
    {
        $children = [
            'P' => "<error type=\"PDOException\">T::t\nPDOException: Connection refused\n\n/app/T.php:3</error>",
            'Q' => "<error type=\"RuntimeException\">T::t\nRuntimeException: Connection refused\n\n/app/T.php:3</error>",
            'A' => "<failure type=\"Assertion\">T::t\nFailed asserting that 2 is identical to 1.\n\n/app/T.php:5</failure>",
            'B' => "<failure type=\"Assertion\">T::t\nFailed asserting that 3 is identical to 1.\n\n/app/T.php:5</failure>",
            'C' => "<failure type=\"Assertion\">T::t\nFailed asserting that null is not null.\n\n/app/T.php:9</failure>",
            'N' => '<failure/>',
            'g' => '',
            's' => '<skipped/>',
        ];
        $passes = [];
        foreach (str_split($tokens) as $token) {
            $report = $token === '!'
                ? JunitReport::missing()
                : self::junit("<testcase classname=\"T\" name=\"t\">{$children[$token]}</testcase>");
            $passes[] = ['reports' => ['suite' => $report], 'jobs' => ['suite' => FlapReport::JOB_PASSED]];
        }

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame($expected, self::failures($report));
    }

    /**
     * @return array<string, array{string, list<array{type: string, message: string, count: int}>}>
     */
    public function failureGroups(): array
    {
        $pdo = ['type' => 'PDOException', 'message' => 'Connection refused'];
        $two = ['type' => 'Assertion', 'message' => 'Failed asserting that 2 is identical to 1.'];
        $three = ['type' => 'Assertion', 'message' => 'Failed asserting that 3 is identical to 1.'];
        $null = ['type' => 'Assertion', 'message' => 'Failed asserting that null is not null.'];

        return [
            'never failed'                             => ['gg', []],
            'the same failure every time'              => ['PPP', [$pdo + ['count' => 3]]],
            'one failure, values differ: first shown'  => ['AB', [$two + ['count' => 2]]],
            'the other one first'                      => ['BA', [$three + ['count' => 2]]],
            'two failures, in order of appearance'     => ['AC', [$two + ['count' => 1], $null + ['count' => 1]]],
            'the same two, the other way round'        => ['CA', [$null + ['count' => 1], $two + ['count' => 1]]],
            'the most frequent first'                  => ['ACC', [$null + ['count' => 2], $two + ['count' => 1]]],
            'most frequent first, not adjacent'        => ['APgP', [$pdo + ['count' => 2], $two + ['count' => 1]]],
            'same message, another type'               => ['PQ', [$pdo + ['count' => 1], ['type' => 'RuntimeException', 'message' => 'Connection refused', 'count' => 1]]],
            'no type and no text'                      => ['NN', [['type' => '', 'message' => '', 'count' => 2]]],
            'nothing beside something'                 => ['NP', [['type' => '', 'message' => '', 'count' => 1], $pdo + ['count' => 1]]],
            'an unwritten pass adds nothing'           => ['P!P', [$pdo + ['count' => 2]]],
            'a skipped pass adds nothing'              => ['PsP', [$pdo + ['count' => 2]]],
        ];
    }

    /** @test The same test id in two jobs is two rows, each with its own failures. */
    public function failures_are_kept_apart_by_job(): void
    {
        $failing = static function (string $type): JunitReport {
            return self::junit("<testcase classname=\"T\" name=\"t\"><error type=\"$type\">boom</error></testcase>");
        };
        $passes = [
            [
                'reports' => ['unit' => $failing('A'), 'feature' => $failing('B')],
                'jobs'    => ['unit' => FlapReport::JOB_FAILED, 'feature' => FlapReport::JOB_FAILED],
            ],
        ];

        $report = (new FlapAggregator(1))->aggregate('tests', ['unit' => 'u.xml', 'feature' => 'f.xml'], $passes);

        $this->assertSame(
            [
                'unit'    => [['type' => 'A', 'message' => 'boom', 'count' => 1]],
                'feature' => [['type' => 'B', 'message' => 'boom', 'count' => 1]],
            ],
            array_column($report->getTests(), 'failures', 'job')
        );
    }

    /**
     * @return list<array{type: string, message: string, count: int}>
     */
    private static function failures(FlapReport $report, string $test = 'T::t'): array
    {
        foreach ($report->getTests() as $row) {
            if ($row['test'] === $test) {
                return $row['failures'];
            }
        }
        self::fail("No row for $test");
    }

    /**
     * @test
     * @dataProvider unreadableReports
     */
    public function an_unreadable_pass_is_reported_as_an_anomaly_with_its_reason(JunitReport $unreadable, string $reason): void
    {
        $passes = self::passes('gg');
        $passes[1]['reports']['suite'] = $unreadable;

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame([['pass' => 2, 'job' => 'suite', 'reason' => $reason]], $report->getAnomalies());
    }

    /**
     * @return array<string, array{JunitReport, string}>
     */
    public function unreadableReports(): array
    {
        return [
            'not written'       => [JunitReport::missing(), JunitReport::FILE_MISSING],
            'not parseable'     => [JunitReport::fromString('<testsuites>'), JunitReport::FILE_CORRUPT],
            'could not clear'   => [JunitReport::stale(), JunitReport::FILE_STALE],
        ];
    }

    /** @test */
    public function a_pass_without_a_report_for_a_junit_job_counts_as_not_written(): void
    {
        $passes = self::passes('g');
        $passes[] = ['reports' => [], 'jobs' => ['suite' => FlapReport::JOB_FAILED]];

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame([['pass' => 2, 'job' => 'suite', 'reason' => JunitReport::FILE_MISSING]], $report->getAnomalies());
    }

    /** @test */
    public function collisions_are_listed_with_their_pass(): void
    {
        $passes = self::passes('g');
        $passes[] = [
            'reports' => ['suite' => self::junit(self::testcase('g') . self::testcase('n'))],
            'jobs'    => ['suite' => FlapReport::JOB_FAILED],
        ];

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame([['pass' => 2, 'job' => 'suite', 'test' => 'T::t']], $report->getCollisions());
        $this->assertSame(FlapReport::FLAKY, self::row($report)['class']);
    }

    /** @test */
    public function the_same_test_id_in_two_jobs_is_two_rows(): void
    {
        $both = self::junit(self::testcase('g'));
        $passes = [['reports' => ['unit' => $both, 'feature' => $both], 'jobs' => []]];

        $report = (new FlapAggregator(1))->aggregate('tests', ['unit' => 'u.xml', 'feature' => 'f.xml'], $passes);

        $this->assertSame(['unit', 'feature'], array_column($report->getTests(), 'job'));
    }

    /** @test */
    public function job_rows_count_outcomes_for_jobs_with_and_without_junit(): void
    {
        $readable = self::junit(self::testcase('g'));
        $passes = [
            ['reports' => ['suite' => $readable], 'jobs' => ['suite' => FlapReport::JOB_PASSED, 'lint' => FlapReport::JOB_FAILED]],
            ['reports' => ['suite' => JunitReport::missing()], 'jobs' => ['suite' => FlapReport::JOB_FAILED, 'lint' => FlapReport::JOB_SKIPPED]],
            ['reports' => ['suite' => $readable], 'jobs' => ['suite' => FlapReport::JOB_PASSED, 'lint' => FlapReport::JOB_FAILED]],
        ];

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame([
            ['name' => 'suite', 'junit' => 'junit.xml', 'passed' => 2, 'failed' => 1, 'skipped' => 0, 'readablePasses' => 2],
            ['name' => 'lint', 'junit' => null, 'passed' => 0, 'failed' => 2, 'skipped' => 1, 'readablePasses' => 0],
        ], $report->getJobs());
    }

    /** @test */
    public function a_junit_job_that_never_ran_still_gets_a_row(): void
    {
        $passes = [['reports' => ['suite' => JunitReport::missing()], 'jobs' => []]];

        $report = (new FlapAggregator(1))->aggregate('tests', self::JUNIT, $passes);

        $this->assertSame(
            [['name' => 'suite', 'junit' => 'junit.xml', 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'readablePasses' => 0]],
            $report->getJobs()
        );
        $this->assertSame([], $report->getTests());
    }

    /**
     * @test
     * @dataProvider thresholdsBelowOne
     */
    public function a_threshold_below_one_behaves_as_one(int $threshold): void
    {
        $report = (new FlapAggregator($threshold))->aggregate('tests', self::JUNIT, self::passes('gn'));

        $this->assertSame(1, $report->getThreshold());
        $this->assertSame(FlapReport::FLAKY, self::row($report)['class']);
    }

    /**
     * @return array<string, array{int}>
     */
    public function thresholdsBelowOne(): array
    {
        return ['zero' => [0], 'negative' => [-3]];
    }

    /** @test */
    public function the_report_carries_flow_and_number_of_passes(): void
    {
        $report = (new FlapAggregator(2))->aggregate('tests', self::JUNIT, self::passes('ggg'));

        $this->assertSame(['tests', 3, 2], [$report->getFlow(), $report->getRepeat(), $report->getThreshold()]);
    }
}
