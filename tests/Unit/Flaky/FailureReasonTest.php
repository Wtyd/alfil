<?php

declare(strict_types=1);

namespace Tests\Unit\Flaky;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Flaky\FailureReason;

/**
 * Table E of tests/Unit/Flaky/factors.md: what `flow --repeat` reads from a
 * `<failure>` or `<error>` (P2–P5) and when two of them are the same failure
 * (G1). The text shapes are the ones PHPUnit 9.6 / 13.4, ParaTest and Pest 5.4
 * write; none of them writes a `message` attribute.
 */
class FailureReasonTest extends UnitTestCase
{
    private const TRACE = "\n\n/app/tests/SampleTest.php:16\n/app/vendor/phpunit/phpunit/phpunit:106";

    // ── P4: the shape of the text ─────────────────────────────────────────

    /**
     * @test
     * @dataProvider texts
     */
    public function it_reads_the_message_from_the_text(string $type, string $name, string $text, string $expected): void
    {
        $reason = FailureReason::fromJunit($type, '', $text, $name);

        $this->assertSame([$type, $expected], [$reason->getType(), $reason->getMessage()]);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function texts(): array
    {
        $assertion = 'PHPUnit\Framework\ExpectationFailedException';

        return [
            // PHPUnit and ParaTest: the test on a line of its own, then the message.
            'phpunit · assertion' => [
                $assertion, 'testFails',
                'Sample\SampleTest::testFails' . "\nFailed asserting that 2 is identical to 1." . self::TRACE,
                'Failed asserting that 2 is identical to 1.',
            ],
            'phpunit · a message of the test before the assertion' => [
                $assertion, 'testFails',
                "Sample\\SampleTest::testFails\nthe discount was not applied\nFailed asserting that false is true." . self::TRACE,
                'the discount was not applied',
            ],
            'phpunit · a diff after the message' => [
                $assertion, 'testFails',
                "Sample\\SampleTest::testFails\nFailed asserting that two strings are identical.\n--- Expected\n+++ Actual\n@@ @@\n-'a'\n+'b'" . self::TRACE,
                'Failed asserting that two strings are identical.',
            ],
            'phpunit 9.6 · data set with its arguments' => [
                $assertion, 'testSets with data set "two"',
                "Sample\\SampleTest::testSets with data set \"two\" (2)\nFailed asserting that 2 is less than 2." . self::TRACE,
                'Failed asserting that 2 is less than 2.',
            ],
            'phpunit 13 · data set without arguments' => [
                $assertion, 'testSets with data set #0',
                "Sample\\SampleTest::testSets with data set #0\nFailed asserting that 3 is less than 2." . self::TRACE,
                'Failed asserting that 3 is less than 2.',
            ],
            'phpunit · an exception, prefixed with its class' => [
                'PDOException', 'testDb',
                "Sample\\SampleTest::testDb\nPDOException: SQLSTATE[HY000] [2002] Connection refused" . self::TRACE,
                'SQLSTATE[HY000] [2002] Connection refused',
            ],
            'phpunit · a namespaced exception' => [
                'Illuminate\Database\QueryException', 'testDb',
                "Sample\\SampleTest::testDb\nIlluminate\\Database\\QueryException: SQLSTATE[08006] server closed the connection" . self::TRACE,
                'SQLSTATE[08006] server closed the connection',
            ],
            'phpunit · an exception without a message' => [
                'RuntimeException', 'testEmpty',
                "Sample\\SampleTest::testEmpty\nRuntimeException: " . self::TRACE,
                '',
            ],
            'phpunit · a message of several lines, blank ones included' => [
                'LogicException', 'testLines',
                "Sample\\SampleTest::testLines\nLogicException: first line of the message\nsecond line\n\nfourth line" . self::TRACE,
                'first line of the message',
            ],
            'phpunit · a class written with dots' => [
                $assertion, 'testFails',
                "Sample.SampleTest::testFails\nFailed asserting that 2 is identical to 1." . self::TRACE,
                'Failed asserting that 2 is identical to 1.',
            ],

            // Pest: the name of the test and the message on the same line, nothing in between.
            'pest · assertion' => [
                $assertion, 'it fails an expectation',
                "it fails an expectationFailed asserting that 1 is identical to 2.\nat pest/SamplePestTest.php:8",
                'Failed asserting that 1 is identical to 2.',
            ],
            'pest · an exception' => [
                'PDOException', 'it throws',
                "it throwsPDOException: SQLSTATE[HY000] [2002] Connection refused\nat pest/SamplePestTest.php:16",
                'SQLSTATE[HY000] [2002] Connection refused',
            ],
            'pest · an exception without a message' => [
                'RuntimeException', 'it throws',
                "it throwsRuntimeException\nat pest/SamplePestTest.php:28",
                '',
            ],
            'pest · data set, quotes inside quotes' => [
                $assertion, 'it works with data set "dataset "two""',
                "it works with data set \"dataset \"two\"\"Failed asserting that 2 is less than 2.\nat pest/SamplePestTest.php:32",
                'Failed asserting that 2 is less than 2.',
            ],
            'pest · describe block' => [
                $assertion, '`orders` → it applies the discount',
                "`orders` → it applies the discountFailed asserting that two strings are identical.\nat pest/SamplePestTest.php:42",
                'Failed asserting that two strings are identical.',
            ],

            // Anything else: the first line, as it is.
            'no text'                               => ['X', 't', '', ''],
            'only white space'                      => ['X', 't', " \n\t \n", ''],
            'one line, nothing to strip'            => ['', 't', 'boom', 'boom'],
            'first line of a foreign stack trace'   => ['', 't', "Connection lost\n\tat Foo.java:12", 'Connection lost'],
            'windows line endings'                  => ['', 't', "Connection lost\r\nat Foo.cs:12", 'Connection lost'],
            'leading blank lines'                   => ['', 't', "\n\n  boom\ntrace", 'boom'],
            'white space is collapsed'              => ['', 't', "a\tb   c \n", 'a b c'],
            'a test without a name'                 => ['', '', "Sample\\SampleTest::\nboom", 'Sample\SampleTest::'],
            'the type only as a whole prefix'       => ['Error', 't', 'Errors were found in 3 files', 'Errors were found in 3 files'],
            'the type and a colon, nothing else'    => ['RuntimeException', 't', 'RuntimeException:', ''],
            'the type, then more of the same word'  => ['RuntimeException', 't', 'RuntimeExceptionally bad', 'RuntimeExceptionally bad'],
            'the name inside the line, not leading' => ['', 'testX', 'failed in testX badly', 'failed in testX badly'],
            'class::name followed by more text'     => ['', 'testX', 'A\B::testX failed badly', 'A\B::testX failed badly'],
            'the identity line and nothing else'    => ['', 'testX', 'A\B::testX', ''],
        ];
    }

    // ── P2: the message attribute ─────────────────────────────────────────

    /**
     * @test
     * @dataProvider messageAttributes
     */
    public function a_message_attribute_wins_over_the_text(string $attribute, string $text, string $expected): void
    {
        $this->assertSame($expected, FailureReason::fromJunit('PDOException', $attribute, $text, 'testX')->getMessage());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function messageAttributes(): array
    {
        $text = "A\\B::testX\nPDOException: from the text\n\n/app/T.php:3";

        return [
            'absent or empty: the text'         => ['', $text, 'from the text'],
            'only white space: the text'        => [" \n ", $text, 'from the text'],
            'one line'                          => ['database is gone', $text, 'database is gone'],
            'several lines: the first'          => ["database is gone\nretry later", $text, 'database is gone'],
            'prefixed with the type'            => ['PDOException: database is gone', $text, 'database is gone'],
            'not stripped of the test name'     => ['testX timed out', $text, 'testX timed out'],
            'an attribute and no text'          => ['database is gone', '', 'database is gone'],
            'leading blank lines: the first line with text' => ["\n  \ndatabase is gone", $text, 'database is gone'],
        ];
    }

    /** @test */
    public function the_type_is_kept_as_written_and_empty_when_absent(): void
    {
        $this->assertSame(
            ['PHPUnit\Framework\ExpectationFailedException', ''],
            [
                FailureReason::fromJunit(' PHPUnit\Framework\ExpectationFailedException ', '', 'x', 't')->getType(),
                FailureReason::fromJunit('', '', 'x', 't')->getType(),
            ]
        );
    }

    // ── P5: length ────────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider lengths
     */
    public function a_message_is_cut_at_two_hundred_characters(string $character, int $length, int $keptOfTheMessage): void
    {
        $message = FailureReason::fromJunit('', '', str_repeat($character, $length), 't')->getMessage();

        $expected = str_repeat($character, $keptOfTheMessage) . ($keptOfTheMessage < $length ? '…' : '');
        $this->assertSame([$expected, min($length, 200)], [$message, mb_strlen($message, 'UTF-8')]);
    }

    /**
     * @test The cut keeps the beginning of the message: a line of one repeated
     *       character cannot tell which end was kept.
     */
    public function a_cut_message_keeps_its_beginning(): void
    {
        $message = FailureReason::fromJunit('', '', 'start' . str_repeat('a', 300), 't')->getMessage();

        $this->assertSame('start' . str_repeat('a', 194) . '…', $message);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public function lengths(): array
    {
        return [
            'one below the limit'              => ['a', 199, 199],
            'at the limit'                     => ['a', 200, 200],
            'one above the limit'              => ['a', 201, 199],
            'far above the limit'              => ['a', 5000, 199],
            'multibyte, at the limit'          => ['ñ', 200, 200],
            'multibyte, one above the limit'   => ['ñ', 201, 199],
            'four bytes a character, above'    => ['😀', 300, 199],
        ];
    }

    // ── G1: when two failures are the same failure ────────────────────────

    /**
     * @test
     * @dataProvider sameFailure
     */
    public function failures_that_differ_only_in_numbers_and_ids_share_a_group(string $first, string $second): void
    {
        $this->assertSame(
            FailureReason::fromJunit('RuntimeException', '', $first, 't')->groupKey(),
            FailureReason::fromJunit('RuntimeException', '', $second, 't')->groupKey()
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function sameFailure(): array
    {
        return [
            'identical' => ['Connection refused', 'Connection refused'],
            'a duration, a run id and an order number' => [
                'Timeout after 5.123s reading /tmp/run-6b1bdc0e14233/cache.json (order #2751)',
                'Timeout after 0.5s reading /tmp/run-6b1bdc4f5c7c4/cache.json (order #9)',
            ],
            'a uuid' => [
                'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 was lost',
                'Job f47ac10b-58cc-4372-a567-0e02b2c3d479 was lost',
            ],
            'a uuid in capitals' => [
                'Job 6BA7B810-9DAD-11D1-80B4-00C04FD430C8 was lost',
                'Job f47ac10b-58cc-4372-a567-0e02b2c3d479 was lost',
            ],
            'a hash'                   => ['Object 3f2a9c1d7e was gone', 'Object 9b8c7d6e5f4a3b2c1d was gone'],
            'a clock time'             => ['Deadlock at 12:34:56', 'Deadlock at 01:02:03'],
            'numbers of other lengths' => ['Expected 3 rows, got 12', 'Expected 10 rows, got 7'],
            'the values of an assertion' => [
                'Failed asserting that 404 is identical to 200.',
                'Failed asserting that 500 is identical to 200.',
            ],
            'white space'              => ["Connection  refused", "Connection\trefused"],
            'beyond the cut'           => [str_repeat('a', 250) . 'x', str_repeat('a', 250) . 'y'],
        ];
    }

    /**
     * @test
     * @dataProvider differentFailures
     */
    public function failures_that_differ_in_anything_else_do_not(string $firstType, string $first, string $secondType, string $second): void
    {
        $this->assertNotSame(
            FailureReason::fromJunit($firstType, '', $first, 't')->groupKey(),
            FailureReason::fromJunit($secondType, '', $second, 't')->groupKey()
        );
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function differentFailures(): array
    {
        return [
            'another word'                         => ['X', 'Connection refused', 'X', 'Connection reset'],
            'another type, same message'           => ['PDOException', 'Connection refused', 'RuntimeException', 'Connection refused'],
            'a type against none'                  => ['PDOException', 'boom', '', 'boom'],
            'a word made of hex letters'           => ['X', 'page was defaced', 'X', 'page was effaced'],
            'a short hex word is not an id'        => ['X', 'commit abc123 failed', 'X', 'commit abd123 failed'],
            'letter case'                          => ['X', 'Connection refused', 'X', 'connection refused'],
            'a number against no number'           => ['X', 'retry 3', 'X', 'retry'],
            'type and message swapped'             => ['a', 'b', 'b', 'a'],
            'the type is not part of the message'  => ['a b', 'c', 'a', 'b c'],
        ];
    }

    /** @test The key groups; it is never what the report shows. */
    public function the_message_keeps_its_numbers(): void
    {
        $reason = FailureReason::fromJunit('X', '', 'Timeout after 5.123s (order #2751)', 't');

        $this->assertSame('Timeout after 5.123s (order #2751)', $reason->getMessage());
    }
}
