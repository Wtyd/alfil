<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Why a test failed, as the embedded .phar reads it (tests/System/Release/factors-4.1.md).
 * The unit tests cover the heuristic; these make sure the binary a user
 * installs reads what PHPUnit and Pest really write, groups it and cuts it.
 *
 * Each job "runs" by copying the junit file prepared for that pass, so a test
 * decides, pass by pass, exactly what the tool wrote.
 *
 * @group release
 */
class RepeatFailureReasonReleaseTest extends ReleaseTestCase
{
    private const FIXTURES = 'tests/Unit/Flaky/fixtures';

    private string $configPath;

    /** @var array<string, array<string, mixed>> */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pass k copies <dir>/pass-<k>.xml to the job's junit file and fails, as a suite with failures does.
        file_put_contents(self::TESTS_PATH . '/replay.php', <<<'PHP'
<?php
[, $dir, $out] = $argv;
$pass = is_file("$dir/counter") ? (int) file_get_contents("$dir/counter") : 0;
file_put_contents("$dir/counter", (string) ($pass + 1));
copy("$dir/pass-$pass.xml", $out);
exit(1);
PHP);
        $this->configPath = self::TESTS_PATH . '/githooks.php';
    }

    /**
     * A job whose junit file is, pass after pass, each of the given documents.
     *
     * @param string[] $passes one junit document a pass
     */
    private function job(string $name, array $passes): void
    {
        $dir = self::TESTS_PATH . "/$name";
        mkdir($dir);
        foreach (array_values($passes) as $pass => $junit) {
            file_put_contents("$dir/pass-$pass.xml", $junit);
        }

        $this->jobs[$name] = [
            'type'   => 'custom',
            'script' => PHP_BINARY . ' ' . self::TESTS_PATH . "/replay.php $dir $dir/junit.xml",
            'junit'  => "$dir/junit.xml",
        ];
        $this->configurationFileBuilder
            ->withoutDefaults()
            ->addV3Flow('tests', array_keys($this->jobs))
            ->setV3Jobs($this->jobs);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildPhp());
    }

    private static function fixture(string $file): string
    {
        return (string) file_get_contents(self::FIXTURES . "/$file");
    }

    private static function junit(string $child): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="s">'
            . "<testcase classname=\"T\" name=\"t\">$child</testcase></testsuite></testsuites>";
    }

    /**
     * @return array<string, mixed> the flap report
     */
    private function repeat(int $passes): array
    {
        exec("$this->alfil flow tests --repeat=$passes --format=json --config=$this->configPath 2>/dev/null", $output, $exitCode);

        $decoded = json_decode(implode("\n", $output), true);
        $this->assertIsArray($decoded, 'stdout must be the flap report and nothing else');
        $this->assertSame(1, $exitCode, 'a test that fails in every pass fails the command');

        return $decoded;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, list<array{type: string, message: string, count: int}>> "job test" => failures
     */
    private static function failuresByTest(array $report): array
    {
        $failures = [];
        foreach ($report['tests'] as $row) {
            $failures["{$row['job']} {$row['test']}"] = $row['failures'];
        }

        return $failures;
    }

    /**
     * @test
     *
     * The junit files of one sample suite as PHPUnit 9.6, PHPUnit 13.4 and
     * Pest 5.4 wrote it. PHPUnit opens the text with `Class::test` on its own
     * line; Pest glues the name of the test to the message. An exception
     * repeats its class before the message, and may have no message at all.
     */
    public function the_phar_reads_the_reason_from_what_phpunit_and_pest_write(): void
    {
        $this->job('phpunit9', [self::fixture('phpunit-9.6.xml'), self::fixture('phpunit-9.6.xml')]);
        $this->job('phpunit13', [self::fixture('phpunit-13.4.xml'), self::fixture('phpunit-13.4.xml')]);
        $this->job('pest5', [self::fixture('pest-5.4.xml'), self::fixture('pest-5.4.xml')]);
        $assertion = 'PHPUnit\Framework\ExpectationFailedException';
        $twice = static function (string $type, string $message): array {
            return [['type' => $type, 'message' => $message, 'count' => 2]];
        };

        $failures = self::failuresByTest($this->repeat(2));

        $expected = [
            'phpunit9 Sample.SampleTest::testPasses'                      => [],
            'phpunit9 Sample.SampleTest::testAssertionWithCustomMessage'  => $twice($assertion, 'the discount was not applied'),
            'phpunit9 Sample.SampleTest::testThrowsPdo'                   => $twice('PDOException', 'SQLSTATE[HY000] [2002] Connection refused'),
            'phpunit9 Sample.SampleTest::testMultilineMessage'            => $twice('LogicException', 'first line of the message'),
            'phpunit9 Sample.SampleTest::testEmptyMessage'                => $twice('RuntimeException', ''),
            'phpunit9 Sample.SampleTest::testUtf8Message'                 => $twice('PHPUnit\Framework\AssertionFailedError', 'año: “comillas” — 10 € <tag> & "quotes"'),
            'phpunit9 Sample.SampleTest::testWithDataSets with data set "two"' => $twice($assertion, 'Failed asserting that 2 is less than 2.'),
            'phpunit9 Sample.SampleTest::testSkipped'                     => [],
            'phpunit13 Sample.SampleTest::testStringDiff'                 => $twice($assertion, 'Failed asserting that two strings are identical.'),
            'phpunit13 Sample.SampleTest::testThrowsPdo'                  => $twice('PDOException', 'SQLSTATE[HY000] [2002] Connection refused'),
            'phpunit13 Sample.SampleTest::testWithDataSets with data set #0' => $twice($assertion, 'Failed asserting that 3 is less than 2.'),
            'phpunit13 Sample.TearDownTest::testPassesButTearDownThrows'  => $twice('DomainException', 'tearDown blew up'),
            'pest5 Pest.SamplePestTest::it passes'                        => [],
            'pest5 Pest.SamplePestTest::it fails an expectation'          => $twice($assertion, 'Failed asserting that 1 is identical to 2.'),
            'pest5 Pest.SamplePestTest::it fails with a custom message'   => $twice($assertion, 'the discount was not applied'),
            'pest5 Pest.SamplePestTest::it throws a pdo exception'        => $twice('PDOException', 'SQLSTATE[HY000] [2002] Connection refused'),
            'pest5 Pest.SamplePestTest::it throws with an empty message'  => $twice('RuntimeException', ''),
            'pest5 Pest.SamplePestTest::it works with datasets with data set "dataset "two""' => $twice($assertion, 'Failed asserting that 2 is less than 2.'),
            'pest5 Pest.SamplePestTest::`orders` → it applies the discount' => $twice($assertion, 'Failed asserting that two strings are identical.'),
        ];
        $this->assertSame($expected, array_intersect_key(array_merge($expected, $failures), $expected));
    }

    /**
     * @test
     *
     * Over every test of the three real files: the failures of a test add up
     * to the passes it failed in, and a test that never failed has none.
     */
    public function the_failures_of_every_test_add_up_to_the_passes_it_failed_in(): void
    {
        $this->job('phpunit9', [self::fixture('phpunit-9.6.xml'), self::fixture('phpunit-9.6.xml')]);
        $this->job('phpunit13', [self::fixture('phpunit-13.4.xml'), self::fixture('phpunit-13.4.xml')]);
        $this->job('pest5', [self::fixture('pest-5.4.xml'), self::fixture('pest-5.4.xml')]);

        $report = $this->repeat(2);

        $this->assertCount(19 + 19 + 13, $report['tests'], 'every testcase of the three files is a row');
        foreach ($report['tests'] as $row) {
            $this->assertSame(
                $row['failed'],
                array_sum(array_column($row['failures'], 'count')),
                "{$row['job']} {$row['test']}"
            );
        }
    }

    /**
     * @test
     *
     * The same failure does not read the same twice. Passes that differ only
     * in a uuid, a hexadecimal id or a number are one failure, shown with the
     * message of the first; another wording, or another class, is another one.
     */
    public function passes_that_differ_only_in_ids_and_numbers_are_one_failure(): void
    {
        $error = static function (string $type, string $message): string {
            return self::junit("<error type=\"$type\">T::t\n$type: $message\n\n/app/T.php:3</error>");
        };
        $this->job('suite', [
            $error('RuntimeException', 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 timed out after 5.123s in /tmp/run-6b1bdc0e14233'),
            $error('RuntimeException', 'Job f47ac10b-58cc-4372-a567-0e02b2c3d479 timed out after 0.5s in /tmp/run-9f3c2a71b4d05'),
            $error('RuntimeException', 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 was rejected'),
            $error('PDOException', 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 timed out after 5.123s in /tmp/run-6b1bdc0e14233'),
            $error('RuntimeException', 'Job 00000000-0000-4000-8000-000000000000 timed out after 12s in /tmp/run-0a1b2c3d4e5f6'),
        ]);

        $failures = self::failuresByTest($this->repeat(5));

        $this->assertSame(
            [
                ['type' => 'RuntimeException', 'message' => 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 timed out after 5.123s in /tmp/run-6b1bdc0e14233', 'count' => 3],
                ['type' => 'RuntimeException', 'message' => 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 was rejected', 'count' => 1],
                ['type' => 'PDOException', 'message' => 'Job 6ba7b810-9dad-11d1-80b4-00c04fd430c8 timed out after 5.123s in /tmp/run-6b1bdc0e14233', 'count' => 1],
            ],
            $failures['suite T::t']
        );
    }

    /**
     * @test
     * @dataProvider longMessages
     *
     * A message is cut at 200 characters, the ellipsis included — characters,
     * not bytes: the cut never lands inside one.
     */
    public function a_long_message_is_cut_at_two_hundred_characters(string $character, int $length, int $kept): void
    {
        $text = str_repeat($character, $length);
        $junit = self::junit("<failure type=\"Assertion\">T::t\n$text\n\n/app/T.php:3</failure>");
        $this->job('suite', [$junit, $junit]);

        $failures = self::failuresByTest($this->repeat(2));

        $this->assertSame(
            [['type' => 'Assertion', 'message' => str_repeat($character, $kept) . ($kept < $length ? '…' : ''), 'count' => 2]],
            $failures['suite T::t']
        );
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public function longMessages(): array
    {
        return [
            'at the limit'                 => ['a', 200, 200],
            'one above the limit'          => ['a', 201, 199],
            'two bytes a character, above' => ['ñ', 201, 199],
            'four bytes a character, above' => ['😀', 300, 199],
        ];
    }

    /**
     * @test
     * @dataProvider otherShapes
     *
     * Junit files that are not PHPUnit's: a `message` attribute wins over the
     * text, a text is read from its first line, and an element that says
     * nothing still counts as a failure of the pass.
     *
     * @param array{type: string, message: string} $expected
     */
    public function the_phar_reads_junit_files_other_tools_write(string $child, array $expected): void
    {
        $this->job('suite', [self::junit($child), self::junit($child)]);

        $failures = self::failuresByTest($this->repeat(2));

        $this->assertSame([$expected + ['count' => 2]], $failures['suite T::t']);
    }

    /**
     * @return array<string, array{string, array{type: string, message: string}}>
     */
    public function otherShapes(): array
    {
        return [
            'a message attribute' => [
                '<failure type="AssertionError" message="expected 3 rows, got 0">at Suite.check(Suite.java:12)</failure>',
                ['type' => 'AssertionError', 'message' => 'expected 3 rows, got 0'],
            ],
            'only a text, indented' => [
                "<error>\n            Connection lost\n            at Suite.run(Suite.java:40)\n        </error>",
                ['type' => '', 'message' => 'Connection lost'],
            ],
            'a CDATA section with markup' => [
                "<failure type=\"E\"><![CDATA[T::t\nE: <b>boom</b> & more\n\n/app/T.php:3]]></failure>",
                ['type' => 'E', 'message' => '<b>boom</b> & more'],
            ],
            'an empty element' => [
                '<failure/>',
                ['type' => '', 'message' => ''],
            ],
            'an error before a failure: the first one' => [
                '<error type="First">one</error><failure type="Second">two</failure>',
                ['type' => 'First', 'message' => 'one'],
            ],
        ];
    }

    /**
     * @test
     *
     * The text report lists the failures under the test, most frequent first,
     * the class without its namespace; a failure with neither class nor
     * message is still a line.
     */
    public function the_text_report_lists_each_failure_under_its_test(): void
    {
        $pest = self::fixture('pest-5.4.xml');
        $this->job('pest5', [$pest, $pest]);
        $this->job('suite', [
            self::junit('<failure/>'),
            self::junit("<error type=\"App\\Exceptions\\DatabaseDown\">T::t\nApp\\Exceptions\\DatabaseDown: replica lagging\n\n/app/T.php:3</error>"),
        ]);

        passthru("$this->alfil flow tests --repeat=2 --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(1, $exitCode);
        $output = $this->getActualOutput();
        $this->assertStringContainsString(
            "  FAILING   0/2  passed  Pest.SamplePestTest::it fails an expectation  (pest5)\n"
            . "            2x ExpectationFailedException: Failed asserting that 1 is identical to 2.\n",
            $output
        );
        $this->assertStringContainsString(
            "  FAILING   0/2  passed  Pest.SamplePestTest::it throws with an empty message  (pest5)\n"
            . "            2x RuntimeException\n",
            $output
        );
        $this->assertStringContainsString(
            "  FAILING   0/2  passed  T::t  (suite)\n"
            . "            1x (no message)\n"
            . "            1x DatabaseDown: replica lagging\n",
            $output
        );
    }
}
