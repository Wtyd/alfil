<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs\CommitMessage;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Jobs\CommitMessage\CommitMessagePresets;
use Wtyd\Alfil\Jobs\CommitMessage\CommitMessageValidator;

/**
 * Factor table A (FEAT-16): one case per rule × both senses, boundary values
 * (AVL) for the length rules, deterministic evaluation order, subject-case
 * with/without Conventional-Commits prefix, merge/squash/fixup detection, and
 * subject extraction (BOM, CRLF, multibyte length).
 */
class CommitMessageValidatorTest extends UnitTestCase
{
    private CommitMessageValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new CommitMessageValidator();
    }

    /**
     * @test
     * @dataProvider ruleCases
     *
     * @param array<string, mixed> $rules
     */
    public function evaluates_each_rule(string $subject, array $rules, ?string $expectedFailedRule): void
    {
        $outcome = $this->validator->validate($subject, $rules);

        if ($expectedFailedRule === null) {
            $this->assertTrue($outcome->isPassed(), "Expected pass, failed on '{$outcome->getFailedRule()}'");
            $this->assertNull($outcome->getFailedRule());
        } else {
            $this->assertFalse($outcome->isPassed());
            $this->assertSame($expectedFailedRule, $outcome->getFailedRule());
            $this->assertNotNull($outcome->getReason());
        }
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: ?string}> */
    public static function ruleCases(): array
    {
        return [
            // forbid-empty (default true)
            'empty subject fails forbid-empty'          => ['', [], 'forbid-empty'],
            'whitespace-only fails forbid-empty'        => ['   ', [], 'forbid-empty'],
            'forbid-empty disabled allows empty'        => ['', ['forbid-empty' => false], null],
            'non-empty passes when no rules'            => ['anything goes', [], null],

            // min-length (AVL: ==min passes, ==min-1 fails)
            'min-length boundary equal passes'          => ['exactlyten', ['min-length' => 10], null],
            'min-length below fails'                    => ['ninechars', ['min-length' => 10], 'min-length'],

            // max-length (AVL: ==max passes, ==max+1 fails)
            'max-length boundary equal passes'          => ['abcde', ['max-length' => 5], null],
            'max-length above fails'                    => ['abcdef', ['max-length' => 5], 'max-length'],

            // pattern
            'pattern match passes'                      => ['feat: x', ['pattern' => '/^feat: /'], null],
            'pattern miss fails'                        => ['nope', ['pattern' => '/^feat: /'], 'pattern'],

            // forbid-trailing-period (rtrim before checking)
            'trailing period fails'                     => ['ends with dot.', ['forbid-trailing-period' => true], 'forbid-trailing-period'],
            'trailing period after spaces fails'        => ['dot then space. ', ['forbid-trailing-period' => true], 'forbid-trailing-period'],
            'no trailing period passes'                 => ['clean subject', ['forbid-trailing-period' => true], null],
            'trailing period allowed when rule off'     => ['ends with dot.', [], null],

            // subject-case lowercase (strips CC prefix)
            'lowercase ok without prefix'               => ['all lower words', ['subject-case' => 'lowercase'], null],
            'lowercase fails on capital'                => ['Has Capitals', ['subject-case' => 'lowercase'], 'subject-case'],
            'lowercase ok with CC prefix lower desc'    => ['feat(api): add endpoint', ['subject-case' => 'lowercase'], null],
            'lowercase fails with CC prefix cap desc'   => ['feat(api): Add Endpoint', ['subject-case' => 'lowercase'], 'subject-case'],

            // subject-case sentence
            'sentence ok capital first'                 => ['Add endpoint', ['subject-case' => 'sentence'], null],
            'sentence fails lower first'                => ['add endpoint', ['subject-case' => 'sentence'], 'subject-case'],
            'sentence ok with CC prefix cap desc'       => ['feat(api): Add endpoint', ['subject-case' => 'sentence'], null],

            // subject-case null disables
            'subject-case null disables check'          => ['MiXeD CaSe', ['subject-case' => null], null],

            // sentence-case: only the FIRST char counts (kills the /^[A-Z]/ → /[A-Z]/ mutant)
            'sentence fails when only a later char is capital' => ['add Endpoint here', ['subject-case' => 'sentence'], 'subject-case'],

            // corporate convention via custom pattern (tipo (equipo) ID título)
            'corporate pattern passes'                  => ['feat (backend) PROJ-42 add user endpoint', ['pattern' => '/^(feat|fix) \([\w-]+\) [A-Z]+-\d+ .+/'], null],
            'corporate pattern fails missing id'        => ['feat (backend) add user endpoint', ['pattern' => '/^(feat|fix) \([\w-]+\) [A-Z]+-\d+ .+/'], 'pattern'],
        ];
    }

    /**
     * @test
     * @dataProvider mergeCases
     */
    public function detects_merge_squash_fixup(string $subject, bool $expectedSkip): void
    {
        $outcome = $this->validator->validate($subject, ['pattern' => '/^feat: /']);

        $this->assertSame($expectedSkip, $outcome->isMerge());
        if ($expectedSkip) {
            $this->assertTrue($outcome->isPassed(), 'merge-skip implies pass');
        }
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function mergeCases(): array
    {
        return [
            'Merge literal'        => ["Merge branch 'feature/foo'", true],
            'Merge case-insensitive' => ['MERGE pull request #42', true],
            'squash! prefix'       => ['squash! feat: add x', true],
            'fixup! prefix'        => ['fixup! feat: add x', true],
            'Merged is not a merge' => ['Merged feature work', false],
            'regular commit'       => ['plain subject', false],
        ];
    }

    /** @test */
    public function merge_allowed_false_validates_merge_normally(): void
    {
        $outcome = $this->validator->validate(
            "Merge branch 'feature/foo'",
            ['merge-allowed' => false, 'pattern' => '/^feat: /']
        );

        $this->assertFalse($outcome->isMerge());
        $this->assertFalse($outcome->isPassed());
        $this->assertSame('pattern', $outcome->getFailedRule());
    }

    /**
     * @test
     * @dataProvider subjectsThatBreakSeveralRules
     *
     * The committer is told one reason at a time, and always the same one: the
     * first in the fixed order (REQ-015).
     */
    public function evaluation_order_reports_first_failing_rule(string $subject, string $expectedRule): void
    {
        $outcome = $this->validator->validate($subject, CommitMessagePresets::resolve('conventional-commits', []));

        $this->assertSame($expectedRule, $outcome->getFailedRule());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function subjectsThatBreakSeveralRules(): array
    {
        return [
            'empty, too short, without a type'                  => ['', 'forbid-empty'],
            'too short, without a type, a period, capitals'     => ['Add it.', 'min-length'],
            'too long, without a type, a period, capitals'      => [str_repeat('Add it all ', 10) . '.', 'max-length'],
            'without a type, a period, capitals'                => ['Add stuff here.', 'pattern'],
            'a period, capitals'                                => ['feat: Add stuff.', 'forbid-trailing-period'],
        ];
    }

    /**
     * @test
     * @dataProvider conventionalSubjects
     */
    public function the_preset_accepts_every_type_with_and_without_scope_and_breaking_mark(string $subject): void
    {
        $outcome = $this->validator->validate($subject, CommitMessagePresets::resolve('conventional-commits', []));

        $this->assertTrue($outcome->isPassed(), (string) $outcome->getReason());
    }

    /** @return array<string, array{0: string}> */
    public static function conventionalSubjects(): array
    {
        $types = ['feat', 'fix', 'test', 'docs', 'refactor', 'chore', 'ci', 'build', 'perf', 'style', 'revert'];
        $cases = [];
        foreach ($types as $type) {
            foreach (['', '(user-api)', '!', '(user-api)!'] as $rest) {
                $cases["$type$rest"] = ["$type$rest: add a thing"];
            }
        }

        return $cases;
    }

    /** @test */
    public function pattern_failure_surfaces_message_and_example_from_preset(): void
    {
        $rules = CommitMessagePresets::resolve('conventional-commits', []);

        $outcome = $this->validator->validate('Add stuff.', $rules);

        // Conventional-commits pattern fails first relevant rule for 'Add stuff.'
        // (does not match the type prefix). The preset carries a human message
        // and an example.
        $this->assertFalse($outcome->isPassed());
        $this->assertSame('pattern', $outcome->getFailedRule());
        $this->assertSame('feat(api): add user endpoint', $outcome->getExample());
    }

    /** @test */
    public function custom_pattern_has_no_example(): void
    {
        $outcome = $this->validator->validate('nope', ['pattern' => '/^feat: /']);

        $this->assertSame('pattern', $outcome->getFailedRule());
        $this->assertNull($outcome->getExample());
    }

    /**
     * @test
     *
     * With no `pattern-message` the reason is built from a fixed prefix plus
     * the pattern itself, which is the only thing telling the committer what
     * shape the subject was supposed to have. It is the reason printed in the
     * hook's failure block, so pin it whole rather than by substring.
     */
    public function a_custom_pattern_without_its_own_message_reports_the_pattern_in_the_reason(): void
    {
        $outcome = $this->validator->validate('nope', ['pattern' => '/^feat: /']);

        $this->assertSame('Subject must match pattern: /^feat: /', $outcome->getReason());
    }

    /** @test A `pattern-message` replaces the built-in reason; it is not added to it. */
    public function a_custom_pattern_with_its_own_message_reports_that_message_alone(): void
    {
        $outcome = $this->validator->validate(
            'nope',
            ['pattern' => '/^feat: /', 'pattern-message' => 'Start the subject with "feat: ".']
        );

        $this->assertSame('Start the subject with "feat: ".', $outcome->getReason());
    }

    /**
     * @test
     * @dataProvider subjectExtractionCases
     */
    public function extracts_subject(string $raw, string $expectedSubject, int $expectedLength): void
    {
        $subject = CommitMessageValidator::extractSubject($raw);

        $this->assertSame($expectedSubject, $subject);
        $this->assertSame($expectedLength, (int) mb_strlen($subject));
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function subjectExtractionCases(): array
    {
        return [
            'first line only'      => ["feat: x\n\nbody here\n", 'feat: x', 7],
            'CRLF normalized'      => ["feat: x\r\n\r\nbody\r\n", 'feat: x', 7],
            'lone CR normalized'   => ["feat: x\rbody", 'feat: x', 7],
            'BOM stripped'         => ["\xEF\xBB\xBFfeat: x\n", 'feat: x', 7],
            'no newline whole msg' => ['feat: only subject', 'feat: only subject', 18],
            'utf8 counts codepoints' => ["feat: añadir 🚀", 'feat: añadir 🚀', 14],
        ];
    }

    /** @test */
    public function subject_length_is_reported_in_outcome(): void
    {
        $outcome = $this->validator->validate('feat: add endpoint', []);

        $this->assertSame(18, $outcome->getSubjectLength());
    }

    /**
     * @test
     *
     * Length is UTF-8 code points, not bytes (CON-005). '🚀🚀🚀' is 3 code
     * points but 12 bytes; with `strlen` the min-length check would not fire
     * and `subjectLength` would be 12 — both assertions kill the mb_strlen mutant.
     */
    public function length_is_counted_in_utf8_code_points(): void
    {
        $outcome = $this->validator->validate('🚀🚀🚀', ['min-length' => 5]);

        $this->assertSame(3, $outcome->getSubjectLength());
        $this->assertSame('min-length', $outcome->getFailedRule(), '3 code points < min-length 5 must fail');
    }

    /**
     * @test
     *
     * Counterpart on max-length: '🚀🚀' is 2 code points (8 bytes); a
     * `max-length` of 3 must pass — `strlen` (8 > 3) would wrongly fail it.
     */
    public function max_length_uses_code_points_not_bytes(): void
    {
        $outcome = $this->validator->validate('🚀🚀', ['max-length' => 3]);

        $this->assertTrue($outcome->isPassed(), '2 code points <= max-length 3 must pass');
    }
}
