<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Output\NullOutputHandler;

/**
 * `group` and `exclude-group` take a list, `'unit,slow'`, that goes to the tool
 * in one flag: of a flag for each group, PHPUnit 9 obeys the last one alone.
 *
 * With the PHPUnit and the ParaTest in vendor/ and a project of three tests, one
 * in each group. Each test leaves a file, so what ran does not depend on what
 * the tool prints.
 */
class PhpunitGroupListTest extends UnitTestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/alfil-groups-' . bin2hex(random_bytes(6));
        mkdir("$this->project/ran", 0755, true);
        file_put_contents(
            "$this->project/phpunit.xml",
            '<phpunit><testsuites><testsuite name="all"><directory>.</directory></testsuite></testsuites></phpunit>'
        );
        foreach (['Quarantine', 'Slow', 'Unit'] as $group) {
            $test = "/** @group " . strtolower($group) . " */\n"
                . "class {$group}Test extends PHPUnit\\Framework\\TestCase\n{\n"
                . "    public function testItLeavesAFile(): void\n    {\n"
                . "        \$this->assertTrue(touch(__DIR__ . '/ran/$group'));\n    }\n}\n";
            file_put_contents("$this->project/{$group}Test.php", "<?php\n$test");
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->project);
    }

    /** @return array<string, array{string, array<string, string>, string[]}> */
    public function listsOfGroups(): array
    {
        return [
            'phpunit, group'          => ['phpunit', ['group' => 'unit,slow'], ['Slow', 'Unit']],
            'phpunit, exclude-group'  => ['phpunit', ['exclude-group' => 'slow,quarantine'], ['Unit']],
            'paratest, group'         => ['paratest', ['group' => 'unit,slow'], ['Slow', 'Unit']],
            'paratest, exclude-group' => ['paratest', ['exclude-group' => 'slow,quarantine'], ['Unit']],
        ];
    }

    /**
     * @test
     * @dataProvider listsOfGroups
     *
     * @param array<string, string> $groups
     * @param string[] $ran
     */
    public function every_group_of_the_list_counts(string $type, array $groups, array $ran): void
    {
        if (!is_file("vendor/bin/$type")) {
            $this->markTestSkipped("There is no vendor/bin/$type.");
        }
        $job = (new JobRegistry())->create(new JobConfiguration('tests', $type, $groups + [
            'executable-path' => PHP_BINARY . " vendor/bin/$type",
            'config'          => "$this->project/phpunit.xml",
        ]));

        $result = (new FlowExecutor(new NullOutputHandler()))
            ->execute(new FlowPlan('qa', [$job], new OptionsConfiguration()));

        $output = $result->getJobResults()[0]->getOutput();
        $this->assertSame($ran, array_map('basename', glob("$this->project/ran/*")), $output);
        $this->assertTrue($result->isSuccess(), $output);
    }
}
