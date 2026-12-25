<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Output\RenderOptions;

/**
 * `--stats-sort` is an enumerated flag and has to behave like the rest of them
 * (`--allocator`, `--format`, a pest job's `runner`): take the declared value,
 * and say something when it cannot. `RenderOptions` falls back to `exec` for
 * anything it does not recognise, which on its own turns a typo into a table
 * quietly sorted by something other than what was asked for.
 */
class BuildsRenderOptionsTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider statsSortCases
     *
     * @param array<string, mixed> $options
     */
    public function stats_sort_takes_the_declared_value_or_falls_back_out_loud(
        array $options,
        string $expectedSort,
        bool $expectsWarning
    ): void {
        $double = new BuildsRenderOptionsCommandDouble();
        $double->options = ['format' => 'text'] + $options;

        $rendered = $double->call();

        $this->assertSame($expectedSort, $rendered->statsSort);

        if (!$expectsWarning) {
            $this->assertSame([], $double->errLines, 'a valid value must not warn');
            return;
        }

        $this->assertCount(1, $double->errLines);
        $this->assertStringContainsString('--stats-sort expects one of: exec, name, type', $double->errLines[0]);
        $this->assertStringContainsString('Falling back to exec', $double->errLines[0]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}>
     */
    public function statsSortCases(): array
    {
        return [
            // options,                      effective sort,                warns
            'flag absent'      => [[], RenderOptions::STATS_SORT_EXEC, false],
            'empty value'      => [['stats-sort' => ''], RenderOptions::STATS_SORT_EXEC, false],
            'exec declared'    => [['stats-sort' => 'exec'], RenderOptions::STATS_SORT_EXEC, false],
            'name declared'    => [['stats-sort' => 'name'], RenderOptions::STATS_SORT_NAME, false],
            'type declared'    => [['stats-sort' => 'type'], RenderOptions::STATS_SORT_TYPE, false],
            'unknown value'    => [['stats-sort' => 'inventado'], RenderOptions::STATS_SORT_EXEC, true],
            'near-miss typo'   => [['stats-sort' => 'names'], RenderOptions::STATS_SORT_EXEC, true],
            'wrong case'       => [['stats-sort' => 'NAME'], RenderOptions::STATS_SORT_EXEC, true],
        ];
    }

    /**
     * Whether the progress of `--show-progress` goes without color. Factors:
     *   - `--ansi` / `--no-ansi`: neither / `--no-ansi` / `--ansi` / an application without the option
     *   - `NO_COLOR`: unset / empty / any other value
     * What is typed wins over the environment.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string|false, 2: bool}>
     */
    public function colorCases(): array
    {
        return [
            // options,                         NO_COLOR, without color?
            'nothing asked'                  => [['ansi' => null], false, false],
            'NO_COLOR empty: as if unset'    => [['ansi' => null], '', false],
            'NO_COLOR=1'                     => [['ansi' => null], '1', true],
            'NO_COLOR=0: any value counts'   => [['ansi' => null], '0', true],
            '--no-ansi'                      => [['ansi' => false], false, true],
            '--no-ansi and NO_COLOR'         => [['ansi' => false], '1', true],
            '--ansi'                         => [['ansi' => true], false, false],
            '--ansi wins over NO_COLOR'      => [['ansi' => true], '1', false],
            'no such option, NO_COLOR unset' => [[], false, false],
            'no such option, NO_COLOR=1'     => [[], '1', true],
        ];
    }

    /**
     * @test
     * @dataProvider colorCases
     *
     * @param array<string, mixed> $options
     * @param string|false $noColor
     */
    public function color_goes_off_with_no_ansi_or_no_color($options, $noColor, bool $expected): void
    {
        $before = getenv('NO_COLOR');
        $noColor === false ? putenv('NO_COLOR') : putenv("NO_COLOR=$noColor");
        $double = new BuildsRenderOptionsCommandDouble();
        $double->options = ['format' => 'json'] + $options;

        try {
            $this->assertSame($expected, $double->call()->noColor);
        } finally {
            $before === false ? putenv('NO_COLOR') : putenv("NO_COLOR=$before");
        }
    }
}
