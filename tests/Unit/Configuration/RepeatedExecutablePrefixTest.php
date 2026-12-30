<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\FlowConfiguration;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\RepeatedExecutablePrefix;
use Wtyd\Alfil\Configuration\ValidationResult;

/**
 * Factor table: factors-repeated-prefix.md.
 */
class RepeatedExecutablePrefixTest extends TestCase
{
    /**
     * @param array<string, mixed> $global
     * @param array<string, array{0: string[], 1: array<string, mixed>}> $flows name => [jobs, options]
     * @param array<string, mixed> $job
     * @return string[]
     */
    private function warnings(array $global, array $flows, array $job, string $command): array
    {
        $jobs = ['tool' => new JobConfiguration('tool', 'custom', ['script' => $command] + $job)];
        $flowConfigurations = [];
        foreach ($flows as $name => [$jobNames, $options]) {
            $flowConfigurations[$name] = new FlowConfiguration(
                $name,
                $jobNames,
                $options === [] ? null : OptionsConfiguration::fromArray($options, new ValidationResult())
            );
        }
        $config = new ConfigurationResult(
            'alfil.php',
            OptionsConfiguration::fromArray($global, new ValidationResult()),
            $jobs,
            $flowConfigurations,
            null,
            new ValidationResult()
        );

        return (new RepeatedExecutablePrefix())->warnings($config, ['tool' => $command]);
    }

    public function decisionTable(): array
    {
        $prefix = ['executable-prefix' => './php-executable'];
        $inQa = ['qa' => [['tool'], []]];
        $command = './php-executable composer.phar validate';

        return [
            '#1 prefix of the flow' => [[], ['qa' => [['tool'], $prefix]], [], $command, ["flow 'qa'"]],
            '#2 own prefix of the job' => [[], $inQa, $prefix, $command, ["its own 'executable-prefix'"]],
            '#3 job opts out' => [$prefix, $inQa, ['executable-prefix' => ''], $command, []],
            '#4 shares only part of the word' => [$prefix, $inQa, [], './php-executable-2 composer.phar', []],
            '#5 ./x in the command, x in the prefix' => [['executable-prefix' => 'php-executable'], $inQa, [], $command, ["'flows.options'"]],
            '#6 x in the command, ./x in the prefix' => [$prefix, $inQa, [], 'php-executable composer.phar', ["'flows.options'"]],
            '#7 several words, all of them' => [
                ['executable-prefix' => 'docker exec app'], $inQa, [], 'docker exec app php -v', ["'flows.options'"],
            ],
            '#8 several words, only the first two' => [
                ['executable-prefix' => 'docker exec app'], $inQa, [], 'docker exec other php -v', [],
            ],
            '#9 repeated spaces' => [$prefix, $inQa, [], "  ./php-executable \t composer.phar", ["'flows.options'"]],
            '#10 the command is the prefix' => [$prefix, $inQa, [], './php-executable', ["'flows.options'"]],
            '#11 in no flow' => [$prefix, [], [], $command, ["'flows.options'"]],
            '#12 two flows, two prefixes' => [
                [],
                ['a' => [['tool'], $prefix], 'b' => [['tool'], ['executable-prefix' => 'docker exec app']]],
                [],
                $command,
                ["flow 'a'"],
            ],
            '#13 flow opts out, the global still applies' => [
                $prefix, ['qa' => [['tool'], ['executable-prefix' => '']]], [], $command, ["'flows.options'"],
            ],
            '#14 no prefix anywhere' => [[], $inQa, [], $command, []],
            '#15 same prefix global and in the flow' => [
                $prefix, ['qa' => [['tool'], $prefix]], [], $command, ["'flows.options' and flow 'qa'"],
            ],
            '#16 own prefix that is not a string' => [$prefix, $inQa, ['executable-prefix' => [$command]], $command, []],
            'a flow that does not run the job' => [[], ['other' => [[], $prefix]], [], $command, []],
        ];
    }

    /**
     * @test
     * @dataProvider decisionTable
     * @param string[] $sources one per expected warning
     */
    public function it_warns_when_the_command_already_starts_with_its_prefix(
        array $global,
        array $flows,
        array $job,
        string $command,
        array $sources
    ): void {
        $warnings = $this->warnings($global, $flows, $job, $command);

        $this->assertCount(count($sources), $warnings, implode("\n", $warnings));
        foreach ($sources as $i => $source) {
            $this->assertStringStartsWith("Job 'tool': its command already starts with", $warnings[$i]);
            $this->assertStringContainsString("the executable prefix of $source, which adds it again", $warnings[$i]);
        }
    }
}
