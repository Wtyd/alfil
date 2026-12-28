<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use DOMDocument;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\JobResult;
use Wtyd\Alfil\Output\ClaudeCodeResultFormatter;
use Wtyd\Alfil\Output\JsonResultFormatter;
use Wtyd\Alfil\Output\JunitResultFormatter;

/**
 * A tool prints the source it checks, the names of the files and whatever a
 * test wrote, in any encoding. Neither JSON nor XML admits every byte.
 *
 * @see factors-encoding.md
 */
class ReportEncodingTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider printedText
     */
    function a_byte_the_format_does_not_admit_costs_only_that_character(string $printed, string $inJson, string $inXml)
    {
        $result = new FlowResult('qa', [
            new JobResult('lint', false, $printed, '1s', false, null, 'custom', 1),
            new JobResult('other', false, 'what the other job says', '1s', false, null, 'custom', 1),
        ], '2s');

        $json = json_decode((new JsonResultFormatter())->format($result), true);
        $this->assertSame([$inJson, 'what the other job says'], array_column($json['jobs'] ?? [], 'output'));

        $agent = json_decode((new ClaudeCodeResultFormatter())->format($result), true);
        $this->assertSame("## lint\n$inJson\n\n## other\nwhat the other job says", $agent['reason']);

        $failures = $this->xml($result)->getElementsByTagName('failure');
        $this->assertSame($inXml, $failures->item(0)->textContent);
        $this->assertSame('what the other job says', $failures->item(1)->textContent);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> what is printed, in JSON and in XML */
    public function printedText(): array
    {
        $bad = "\u{FFFD}";

        return [
            'latin-1'                    => ["Espa\xf1a.php", "Espa{$bad}a.php", "Espa{$bad}a.php"],
            'a character cut at the end' => ["10 \xe2\x82", "10 $bad", "10 $bad"],
            'one cut at the start'       => ["\xac rest", "$bad rest", "$bad rest"],
            'half a UTF-16 pair'         => ["a\xed\xa0\x80b", "a{$bad}b", "a{$bad}b"],
            'a control character'        => ["1%\x08\x082%", "1%\x08\x082%", "1%$bad{$bad}2%"],
            'a null byte'                => ["a\x00b", "a\x00b", "a{$bad}b"],
            'an escape that is no color' => ["a\x1b(Bb", "a\x1b(Bb", "a$bad(Bb"],
            'a noncharacter'             => ["a\u{FFFE}b", "a\u{FFFE}b", "a{$bad}b"],
            'everything both admit'      => ["ñ €\t\u{1F6A8}\nend", "ñ €\t\u{1F6A8}\nend", "ñ €\t\u{1F6A8}\nend"],
            'bad next to good'           => ["ñ\xf1\x01ñ", "ñ$bad\x01ñ", "ñ$bad{$bad}ñ"],
        ];
    }

    /** @test The names come from alfil.php, which can be saved in latin-1 as the rest of the project. */
    function any_text_of_the_run_can_carry_the_byte()
    {
        $bad = "\u{FFFD}";
        $failed = new JobResult("an\xe1lisis", false, 'boom', '1s', false, "lint Espa\xf1a.php", 'custom', 1, ["Espa\xf1a.php"]);
        $result = new FlowResult("revisi\xf3n", [
            $failed->withKilled("raz\xf3n"),
            JobResult::skipped("\xfaltimo", 'custom', "sin an\xe1lisis"),
        ], '1s');

        $json = json_decode((new JsonResultFormatter())->format($result), true);
        $this->assertSame("revisi{$bad}n", $json['flow'] ?? null);
        [$first, $second] = $json['jobs'];
        $this->assertSame(
            ["an{$bad}lisis", "lint Espa{$bad}a.php", ["Espa{$bad}a.php"], "raz{$bad}n"],
            [$first['name'], $first['command'], $first['paths'], $first['killedReason']]
        );
        $this->assertSame(["{$bad}ltimo", "sin an{$bad}lisis"], [$second['name'], $second['skipReason']]);

        $dom = $this->xml($result);
        $this->assertSame("revisi{$bad}n", $dom->getElementsByTagName('testsuite')->item(0)->getAttribute('name'));
        $cases = $dom->getElementsByTagName('testcase');
        $this->assertSame("an{$bad}lisis", $cases->item(0)->getAttribute('name'));
        $this->assertSame("an{$bad}lisis killed: raz{$bad}n", $cases->item(0)->firstChild->nextSibling->getAttribute('message'));
        $this->assertSame("{$bad}ltimo", $cases->item(1)->getAttribute('name'));
        $this->assertSame("sin an{$bad}lisis", $dom->getElementsByTagName('skipped')->item(0)->getAttribute('message'));
    }

    private function xml(FlowResult $result): DOMDocument
    {
        $dom = new DOMDocument();
        $this->assertTrue(@$dom->loadXML((new JunitResultFormatter())->format($result)), 'The XML cannot be read');

        return $dom;
    }
}
