<?php

declare(strict_types=1);

namespace Tests\Unit\Flaky;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Flaky\JunitReport;
use Wtyd\Alfil\Flaky\TestStatus;

/**
 * Parser side of table A (tests/Unit/Flaky/factors.md): F1 file state, F3
 * testcase status and the identity rule.
 */
class JunitReportTest extends UnitTestCase
{
    private static function wrap(string $testcases): string
    {
        return "<?xml version=\"1.0\"?>\n<testsuites><testsuite name=\"s\">$testcases</testsuite></testsuites>";
    }

    /**
     * @test
     * @dataProvider statusCases
     */
    public function it_normalises_each_testcase_outcome(string $children, string $expected): void
    {
        $report = JunitReport::fromString(self::wrap("<testcase classname=\"T\" name=\"t\">$children</testcase>"));

        $this->assertSame(['T::t' => $expected], $report->getTests());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function statusCases(): array
    {
        return [
            'no child (passed)'     => ['', TestStatus::GREEN],
            'failure'               => ['<failure>boom</failure>', TestStatus::NONGREEN],
            'error'                 => ['<error>boom</error>', TestStatus::NONGREEN],
            'skipped'               => ['<skipped/>', TestStatus::NEUTRAL],
            'warning'               => ['<warning>w</warning>', TestStatus::NEUTRAL],
            'failure beats skipped' => ['<skipped/><failure>boom</failure>', TestStatus::NONGREEN],
            'system-out only'       => ['<system-out>log</system-out>', TestStatus::GREEN],
        ];
    }

    /**
     * @test
     * @dataProvider identities
     */
    public function it_identifies_a_test_by_its_owner_and_verbatim_name(string $attributes, string $expectedId): void
    {
        $report = JunitReport::fromString(self::wrap("<testcase $attributes/>"));

        $this->assertSame([$expectedId], array_keys($report->getTests()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function identities(): array
    {
        return [
            'classname (phpunit)'          => ['classname="A\\BTest" class="X" name="m"', 'A\\BTest::m'],
            'class when no classname (pest)' => ['class="Tests\\Feature\\X" file="f.php" name="it works"', 'Tests\\Feature\\X::it works'],
            'file when no class'           => ['file="tests/x.php" name="m"', 'tests/x.php::m'],
            'name alone'                   => ['name="m"', 'm'],
            'dataset suffix kept verbatim' => ['classname="T" name="m with data set #1"', 'T::m with data set #1'],
            'named dataset kept verbatim'  => ['classname="T" name="m with data set &quot;big&quot;"', 'T::m with data set "big"'],
        ];
    }

    /** @test */
    public function it_reads_testcases_from_nested_suites(): void
    {
        $xml = '<?xml version="1.0"?><testsuites><testsuite name="all">'
            . '<testsuite name="T"><testcase classname="T" name="a"/>'
            . '<testsuite name="T::b"><testcase classname="T" name="b with data set #0"><failure/></testcase></testsuite>'
            . '</testsuite></testsuite></testsuites>';

        $this->assertSame(
            ['T::a' => TestStatus::GREEN, 'T::b with data set #0' => TestStatus::NONGREEN],
            JunitReport::fromString($xml)->getTests()
        );
    }

    /**
     * @test
     * @dataProvider duplicates
     */
    public function a_test_reported_twice_keeps_the_worst_outcome_and_is_flagged(string $first, string $second, string $expected): void
    {
        $report = JunitReport::fromString(self::wrap(
            "<testcase classname=\"T\" name=\"t\">$first</testcase><testcase classname=\"T\" name=\"u\"/>"
            . "<testcase classname=\"T\" name=\"t\">$second</testcase>"
        ));

        $this->assertSame(['T::t' => $expected, 'T::u' => TestStatus::GREEN], $report->getTests());
        $this->assertSame(['T::t'], $report->getCollisions());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function duplicates(): array
    {
        return [
            'green then failure'   => ['', '<failure/>', TestStatus::NONGREEN],
            'failure then green'   => ['<failure/>', '', TestStatus::NONGREEN],
            'skipped then green'   => ['<skipped/>', '', TestStatus::GREEN],
            'green then skipped'   => ['', '<skipped/>', TestStatus::GREEN],
        ];
    }

    /**
     * @test
     * @dataProvider unreadableContents
     */
    public function unreadable_content_is_corrupt_never_an_empty_green_run(string $content): void
    {
        $report = JunitReport::fromString($content);

        $this->assertSame(JunitReport::FILE_CORRUPT, $report->getFileState());
        $this->assertFalse($report->isReadable());
    }

    /**
     * @return array<string, array{string}>
     */
    public function unreadableContents(): array
    {
        return [
            'empty'            => [''],
            'whitespace only'  => ["  \n"],
            'truncated'        => ['<?xml version="1.0"?><testsuites><testsuite name="s"><testcase classname="T" name="a"/>'],
            'not xml'          => ['PHPUnit crashed: Allowed memory size exhausted'],
            'unexpected root'  => ['<?xml version="1.0"?><html><testcase name="a"/></html>'],
        ];
    }

    /** @test */
    public function a_well_formed_suite_without_testcases_is_readable_and_empty(): void
    {
        $report = JunitReport::fromString('<?xml version="1.0"?><testsuite name="s"/>');

        $this->assertSame(JunitReport::FILE_OK, $report->getFileState());
        $this->assertSame([], $report->getTests());
    }

    /** @test */
    public function a_file_that_does_not_exist_is_missing(): void
    {
        $this->assertSame(JunitReport::FILE_MISSING, JunitReport::fromFile('/no/such/junit.xml')->getFileState());
    }

    /** @test */
    public function it_reads_an_existing_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'junit');
        file_put_contents((string) $path, self::wrap('<testcase classname="T" name="a"><error/></testcase>'));

        try {
            $this->assertSame(['T::a' => TestStatus::NONGREEN], JunitReport::fromFile((string) $path)->getTests());
        } finally {
            unlink((string) $path);
        }
    }

    /**
     * `--keep-junit` copies what the pass wrote (table D, K4): a file that
     * parsed and one that did not, never one that is missing or left over.
     *
     * @test
     * @dataProvider fileStates
     */
    public function it_tells_whether_the_file_is_what_the_pass_wrote(JunitReport $report, string $state, bool $written): void
    {
        $this->assertSame([$state, $written], [$report->getFileState(), $report->wasWritten()]);
    }

    /**
     * @return array<string, array{JunitReport, string, bool}>
     */
    public function fileStates(): array
    {
        return [
            'ok'      => [JunitReport::fromString(self::wrap('<testcase classname="T" name="t"/>')), JunitReport::FILE_OK, true],
            'corrupt' => [JunitReport::fromString('<testsuites><testsuite'), JunitReport::FILE_CORRUPT, true],
            'missing' => [JunitReport::missing(), JunitReport::FILE_MISSING, false],
            'stale'   => [JunitReport::stale(), JunitReport::FILE_STALE, false],
        ];
    }

    // ── Table E: why a test failed ───────────────────────────────────────

    /**
     * @param array<string, \Wtyd\Alfil\Flaky\FailureReason> $failures
     * @return array<string, array{string, string}> test id => [type, message]
     */
    private static function reasons(array $failures): array
    {
        return array_map(static function ($reason): array {
            return [$reason->getType(), $reason->getMessage()];
        }, $failures);
    }

    /**
     * P1: one reason a testcase, the first `failure` or `error` in document
     * order, whatever else sits beside it.
     *
     * @test
     * @dataProvider failureChildren
     *
     * @param array{string, string}|null $expected
     */
    public function it_keeps_the_first_failure_or_error_of_a_testcase(string $children, ?array $expected): void
    {
        $report = JunitReport::fromString(self::wrap("<testcase classname=\"T\" name=\"t\">$children</testcase>"));

        $this->assertSame($expected === null ? [] : ['T::t' => $expected], self::reasons($report->getFailures()));
    }

    /**
     * @return array<string, array{string, array{string, string}|null}>
     */
    public function failureChildren(): array
    {
        $failure = '<failure type="F">first</failure>';
        $error = '<error type="E">second</error>';

        return [
            'no child'                      => ['', null],
            'skipped'                       => ['<skipped/>', null],
            'warning'                       => ['<warning>careful</warning>', null],
            'one failure'                   => [$failure, ['F', 'first']],
            'one error'                     => [$error, ['E', 'second']],
            'two failures'                  => [$failure . '<failure type="F2">later</failure>', ['F', 'first']],
            'failure, then error'           => [$failure . $error, ['F', 'first']],
            'error, then failure'           => [$error . $failure, ['E', 'second']],
            'skipped beside a failure'      => ['<skipped/>' . $failure, ['F', 'first']],
            'output before the failure'     => ['<system-out>noise</system-out>' . $failure, ['F', 'first']],
            'an empty element'              => ['<failure/>', ['', '']],
            'no type, only text'            => ['<failure>boom</failure>', ['', 'boom']],
            'a message attribute'           => ['<failure type="F" message="from the attribute">from the text</failure>', ['F', 'from the attribute']],
            'the text in a CDATA section'   => ["<error type=\"E\"><![CDATA[T::t\nE: <b>boom</b> & more\n\n/app/T.php:3]]></error>", ['E', '<b>boom</b> & more']],
            'entities'                      => ['<failure type="F">a &lt;tag&gt; &amp; &quot;quotes&quot;</failure>', ['F', 'a <tag> & "quotes"']],
            'markup inside the element'     => ['<failure type="F">before <b>bold</b> after</failure>', ['F', 'before bold after']],
        ];
    }

    /**
     * P6: a test reported twice keeps the worst outcome; its reason is the
     * one of the first occurrence that was not green.
     *
     * @test
     * @dataProvider duplicatedFailures
     *
     * @param array{string, string} $expected
     */
    public function a_test_reported_twice_keeps_the_reason_of_its_first_failure(string $first, string $second, array $expected): void
    {
        $report = JunitReport::fromString(self::wrap(
            "<testcase classname=\"T\" name=\"t\">$first</testcase><testcase classname=\"T\" name=\"t\">$second</testcase>"
        ));

        $this->assertSame(['T::t' => $expected], self::reasons($report->getFailures()));
    }

    /**
     * @return array<string, array{string, string, array{string, string}}>
     */
    public function duplicatedFailures(): array
    {
        $a = '<failure type="A">first</failure>';
        $b = '<error type="B">second</error>';

        return [
            'passed, then failed'           => ['', $a, ['A', 'first']],
            'failed, then passed'           => [$a, '', ['A', 'first']],
            'failed twice, two reasons'     => [$a, $b, ['A', 'first']],
            'skipped, then failed'          => ['<skipped/>', $b, ['B', 'second']],
            'failed, then skipped'          => [$b, '<skipped/>', ['B', 'second']],
        ];
    }

    /**
     * P7: a file that is not valid UTF-8 does not parse, so nothing of it is
     * read: the pass is an anomaly, as it was.
     *
     * @test
     */
    public function invalid_utf8_makes_the_file_corrupt_and_carries_no_reason(): void
    {
        $report = JunitReport::fromString(self::wrap("<testcase classname=\"T\" name=\"t\"><failure type=\"F\">bro\xC3\x28ken</failure></testcase>"));

        $this->assertSame([JunitReport::FILE_CORRUPT, [], []], [$report->getFileState(), $report->getTests(), $report->getFailures()]);
    }

    /**
     * What the tools really write. The fixtures are the junit files of a
     * sample suite run under each tool, with the paths replaced by /app and
     * the longest traces cut.
     *
     * @test
     * @dataProvider realFiles
     *
     * @param array<string, array{string, string}> $expected
     */
    public function it_reads_the_reasons_the_tools_write(string $fixture, array $expected): void
    {
        $report = JunitReport::fromFile(__DIR__ . "/fixtures/$fixture");

        $this->assertSame($expected, self::reasons($report->getFailures()));
        $this->assertSame(
            array_keys($expected),
            array_keys(array_filter($report->getTests(), static fn(string $status): bool => $status === TestStatus::NONGREEN)),
            'every test that is not green has a reason, and no other'
        );
    }

    /**
     * @return array<string, array{string, array<string, array{string, string}>}>
     */
    public function realFiles(): array
    {
        $assertion = 'PHPUnit\Framework\ExpectationFailedException';

        return [
            'PHPUnit 9.6' => ['phpunit-9.6.xml', [
                'Sample.SampleTest::testAssertionFails'             => [$assertion, 'Failed asserting that 2 is identical to 1.'],
                'Sample.SampleTest::testAssertionWithCustomMessage' => [$assertion, 'the discount was not applied'],
                'Sample.SampleTest::testStringDiff'                 => [$assertion, 'Failed asserting that two strings are identical.'],
                'Sample.SampleTest::testThrowsPdo'                  => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
                'Sample.SampleTest::testThrowsWithVolatileMessage'  => ['RuntimeException', 'Timeout after 5.123s reading /tmp/run-6b1bdc0e14233/cache.json (order #2751)'],
                'Sample.SampleTest::testTypeError'                  => ['TypeError', 'Argument 1 passed to Sample\SampleTest::Sample\{closure}() must be of the type int, string given, called in /app/tests/SampleTest.php on line 44'],
                'Sample.SampleTest::testMultilineMessage'           => ['LogicException', 'first line of the message'],
                'Sample.SampleTest::testUtf8Message'                => ['PHPUnit\Framework\AssertionFailedError', 'año: “comillas” — 10 € <tag> & "quotes"'],
                'Sample.SampleTest::testEmptyMessage'               => ['RuntimeException', ''],
                'Sample.SampleTest::testPreviousException'          => ['RuntimeException', 'outer failure'],
                'Sample.SampleTest::testWithDataSets with data set "two"' => [$assertion, 'Failed asserting that 2 is less than 2.'],
                'Sample.SampleTest::testWithDataSets with data set #0'    => [$assertion, 'Failed asserting that 3 is less than 2.'],
                'Sample.SampleTest::testRisky'                      => ['PHPUnit\Framework\RiskyTestError', 'This test did not perform any assertions'],
                'Sample.TearDownTest::testFailsAndTearDownThrows'   => [$assertion, 'Failed asserting that two strings are identical.'],
                'Sample.TearDownTest::testPassesButTearDownThrows'  => ['DomainException', 'tearDown blew up'],
            ]
            ],
            'PHPUnit 13.4' => ['phpunit-13.4.xml', [
                'Sample.SampleTest::testAssertionFails'             => [$assertion, 'Failed asserting that 2 is identical to 1.'],
                'Sample.SampleTest::testAssertionWithCustomMessage' => [$assertion, 'the discount was not applied'],
                'Sample.SampleTest::testStringDiff'                 => [$assertion, 'Failed asserting that two strings are identical.'],
                'Sample.SampleTest::testThrowsPdo'                  => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
                'Sample.SampleTest::testThrowsWithVolatileMessage'  => ['RuntimeException', 'Timeout after 0.123s reading /tmp/run-6b1bdc4f5c7c4/cache.json (order #7726)'],
                'Sample.SampleTest::testTypeError'                  => ['TypeError', 'Sample\SampleTest::{closure:Sample\SampleTest::testTypeError():41}(): Argument #1 ($x) must be of type int, string given, called in /app/tests/SampleTest.php on line 44'],
                'Sample.SampleTest::testMultilineMessage'           => ['LogicException', 'first line of the message'],
                'Sample.SampleTest::testUtf8Message'                => ['PHPUnit\Framework\AssertionFailedError', 'año: “comillas” — 10 € <tag> & "quotes"'],
                'Sample.SampleTest::testEmptyMessage'               => ['RuntimeException', ''],
                'Sample.SampleTest::testPreviousException'          => ['RuntimeException', 'outer failure'],
                'Sample.SampleTest::testWithDataSets with data set "two"' => [$assertion, 'Failed asserting that 2 is less than 2.'],
                'Sample.SampleTest::testWithDataSets with data set #0'    => [$assertion, 'Failed asserting that 3 is less than 2.'],
                'Sample.TearDownTest::testFailsAndTearDownThrows'   => [$assertion, 'Failed asserting that two strings are identical.'],
                'Sample.TearDownTest::testPassesButTearDownThrows'  => ['DomainException', 'tearDown blew up'],
            ]
            ],
            'ParaTest 6.11' => ['paratest-6.11.xml', [
                'Sample.SampleTest::testWithDataSets with data set "a "quoted" <ñ> & more"' => [$assertion, 'Failed asserting that 2 is less than 2.'],
                'Sample.SampleTest::testAssertionFails'             => [$assertion, 'Failed asserting that 2 is identical to 1.'],
                'Sample.SampleTest::testThrowsPdo'                  => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
                'Sample.SampleTest::testRisky'                      => ['PHPUnit\Framework\RiskyTestError', 'This test did not perform any assertions'],
            ]
            ],
            'ParaTest 7.31' => ['paratest-7.31.xml', [
                'Sample.SampleTest::testWithDataSets with data set "a "quoted" <ñ> & more"' => [$assertion, 'Failed asserting that 2 is less than 2.'],
                'Sample.SampleTest::testAssertionFails'             => [$assertion, 'Failed asserting that 2 is identical to 1.'],
                'Sample.SampleTest::testThrowsPdo'                  => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
            ]
            ],
            // Pest 1 names the file, and not a class, in front of the test.
            'Pest 1.23' => ['pest-1.23.xml', [
                'Tests.SamplePestTest::it fails an expectation'       => [$assertion, 'Failed asserting that 1 is identical to 2.'],
                'Tests.SamplePestTest::it throws a pdo exception'     => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
                'Tests.SamplePestTest::it works with datasets with data set "a "quoted" <ñ> & more"' => [$assertion, 'Failed asserting that 2 is less than 2.'],
            ]
            ],
            'Pest 5.4' => ['pest-5.4.xml', [
                'Pest.SamplePestTest::it fails an expectation'        => [$assertion, 'Failed asserting that 1 is identical to 2.'],
                'Pest.SamplePestTest::it fails with a custom message' => [$assertion, 'the discount was not applied'],
                'Pest.SamplePestTest::it throws a pdo exception'      => ['PDOException', 'SQLSTATE[HY000] [2002] Connection refused'],
                'Pest.SamplePestTest::it throws with a volatile message' => ['RuntimeException', 'Timeout after 5.123s reading /tmp/run-6b1bdc4f9c668/cache.json'],
                'Pest.SamplePestTest::it has a multiline message'     => ['LogicException', 'first line of the message'],
                'Pest.SamplePestTest::it throws with an empty message' => ['RuntimeException', ''],
                'Pest.SamplePestTest::it works with datasets with data set "dataset "two""' => [$assertion, 'Failed asserting that 2 is less than 2.'],
                'Pest.SamplePestTest::it works with datasets with data set "(3)"'           => [$assertion, 'Failed asserting that 3 is less than 2.'],
                'Pest.SamplePestTest::`orders` → it applies the discount' => [$assertion, 'Failed asserting that two strings are identical.'],
            ]
            ],
        ];
    }

    /**
     * The other tests of the same files. A test without assertions is green
     * unless the tool writes an error for it, as PHPUnit 9 and ParaTest 6 do.
     *
     * @test
     * @dataProvider realFilesWithoutTheirFailures
     *
     * @param array<string, string> $expected
     */
    public function it_reads_the_tests_that_did_not_fail(string $fixture, array $expected): void
    {
        $tests = JunitReport::fromFile(__DIR__ . "/fixtures/$fixture")->getTests();

        $this->assertSame($expected, array_diff($tests, [TestStatus::NONGREEN]));
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public function realFilesWithoutTheirFailures(): array
    {
        $paratest = [
            'Sample.Nested.SampleTest::testPasses'                  => TestStatus::GREEN,
            'Sample.SampleTest::testWithDataSets with data set "one"' => TestStatus::GREEN,
            'Sample.SampleTest::testWithDataSets with data set #0'  => TestStatus::GREEN,
            'Sample.SampleTest::testPasses'                         => TestStatus::GREEN,
            'Sample.SampleTest::testSkipped'                        => TestStatus::NEUTRAL,
            'Sample.SampleTest::testIncomplete'                     => TestStatus::NEUTRAL,
        ];
        $phpunit = [
            'Sample.SampleTest::testPasses'                         => TestStatus::GREEN,
            'Sample.SampleTest::testWithDataSets with data set "one"' => TestStatus::GREEN,
            'Sample.SampleTest::testSkipped'                        => TestStatus::NEUTRAL,
            'Sample.SampleTest::testIncomplete'                     => TestStatus::NEUTRAL,
        ];
        $noAssertions = ['Sample.SampleTest::testRisky' => TestStatus::GREEN];

        return [
            'PHPUnit 9.6'   => ['phpunit-9.6.xml', $phpunit],
            'PHPUnit 13.4'  => ['phpunit-13.4.xml', $phpunit + $noAssertions],
            'ParaTest 6.11' => ['paratest-6.11.xml', $paratest],
            'ParaTest 7.31' => ['paratest-7.31.xml', $paratest + $noAssertions],
            'Pest 1.23'     => ['pest-1.23.xml', [
                'Sample.ClassTest::testPasses'                                         => TestStatus::GREEN,
                'Tests.SamplePestTest::it passes'                                      => TestStatus::GREEN,
                'Tests.SamplePestTest::it works with datasets with data set "one"'     => TestStatus::GREEN,
                'Tests.SamplePestTest::it is skipped'                                  => TestStatus::NEUTRAL,
                'Tests.SamplePestTest::it is incomplete'                               => TestStatus::NEUTRAL,
                'Tests.SamplePestTest::it has no assertions'                           => TestStatus::GREEN,
            ]
            ],
            'Pest 5.4'      => ['pest-5.4.xml', [
                'Pest.SamplePestTest::it passes'                                       => TestStatus::GREEN,
                'Pest.SamplePestTest::it works with datasets with data set "dataset "one""' => TestStatus::GREEN,
                'Pest.SamplePestTest::it is skipped'                                   => TestStatus::NEUTRAL,
                'Pest.SamplePestTest::it is a todo'                                    => TestStatus::NEUTRAL,
            ]
            ],
        ];
    }

    /** @test */
    public function the_unreadable_factories_carry_their_state(): void
    {
        $this->assertSame(JunitReport::FILE_STALE, JunitReport::stale()->getFileState());
        $this->assertSame(JunitReport::FILE_MISSING, JunitReport::missing()->getFileState());
        $this->assertSame([], JunitReport::stale()->getTests());
    }
}
