<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — phpcpd, php-cs-fixer, pint and rector feed the Code Climate and SARIF
 * reports. phpcpd is the one the test can run everywhere: it ships in vendor/.
 *
 * @group release
 */
class CodeQualityReportsReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_reports_the_duplicated_code_phpcpd_finds(): void
    {
        $block = "    public function compute(array \$items): int\n    {\n        \$total = 0;\n"
            . "        foreach (\$items as \$item) {\n            if (\$item > 10) {\n                \$total += \$item * 2;\n"
            . "            } elseif (\$item > 5) {\n                \$total += \$item + 3;\n            } else {\n"
            . "                \$total -= \$item;\n            }\n        }\n        return \$total * 3 + 7;\n    }\n";
        foreach (['First', 'Second'] as $class) {
            file_put_contents(self::TESTS_PATH . "/src/$class.php", "<?php\n\nclass $class\n{\n$block}\n");
        }
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['phpcpd_src']]])
            ->setV3Jobs(['phpcpd_src' => [
                'type'            => 'phpcpd',
                'executable-path' => getcwd() . '/vendor/bin/phpcpd',
                'min-lines'       => 5,
                'min-tokens'      => 20,
                'paths'           => [self::TESTS_PATH . '/src'],
            ]
            ]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            '%s flow qa --format=codeclimate --config=%s 2>/dev/null',
            $this->alfil,
            escapeshellarg($config)
        ));

        $issues = json_decode($output, true);
        $this->assertIsArray($issues, $output);
        $this->assertCount(2, $issues, $output);
        $this->assertSame('DuplicatedCode', $issues[0]['check_name']);
        $this->assertNotSame($issues[0]['fingerprint'], $issues[1]['fingerprint']);
    }
}
