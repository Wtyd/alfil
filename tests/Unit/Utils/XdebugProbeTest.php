<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Utils\XdebugProbe;

/**
 * Factor table: factors-xdebug.md.
 */
class XdebugProbeTest extends TestCase
{
    /**
     * @param string[]|null $reported
     */
    private function probe(bool $loaded, string $version, ?array $reported, ?string $env, string $ini): XdebugProbe
    {
        return new class ($loaded, $version, $reported, $env, $ini) extends XdebugProbe {
            private bool $isLoaded;
            private string $xdebugVersion;
            /** @var string[]|null */
            private ?array $reported;
            private ?string $env;
            private string $ini;

            public function __construct(bool $loaded, string $version, ?array $reported, ?string $env, string $ini)
            {
                $this->isLoaded = $loaded;
                $this->xdebugVersion = $version;
                $this->reported = $reported;
                $this->env = $env;
                $this->ini = $ini;
            }

            protected function loaded(): bool
            {
                return $this->isLoaded;
            }

            protected function version(): string
            {
                return $this->xdebugVersion;
            }

            protected function reportedModes(): ?array
            {
                return $this->reported;
            }

            protected function environmentMode(): ?string
            {
                return $this->env;
            }

            protected function iniMode(): string
            {
                return $this->ini;
            }
        };
    }

    public function probes(): array
    {
        $off = null;
        return [
            '#1 not loaded'                  => [false, '', null, null, 'debug', $off],
            '#2 xdebug 2'                    => [true, '2.9.8', null, null, '', 'Xdebug 2.9.8 is loaded'],
            '#3 3.1+ with no mode'           => [true, '3.1.6', [], null, 'debug', $off],
            '#4 3.1+ in debug'               => [true, '3.1.6', ['debug'], null, '', 'mode: debug)'],
            '#5 3.1+ with two modes'         => [true, '3.5.3', ['debug', 'coverage'], null, '', 'mode: debug,coverage)'],
            '#6 3.0 env off wins over ini'   => [true, '3.0.0', null, 'off', 'debug', $off],
            '#7 3.0 ini only'                => [true, '3.0.0', null, null, 'develop', 'mode: develop)'],
            '#8 3.0 list with off and blanks' => [true, '3.0.0', null, ' debug , off ', '', 'mode: debug)'],
            '#9 3.0 empty env wins over ini' => [true, '3.0.0', null, '', 'debug', $off],
        ];
    }

    /**
     * @test
     * @dataProvider probes
     */
    public function it_warns_only_when_xdebug_slows_alfil_down(
        bool $loaded,
        string $version,
        ?array $reported,
        ?string $env,
        string $ini,
        ?string $expected
    ): void {
        $warning = $this->probe($loaded, $version, $reported, $env, $ini)->warning();

        if ($expected === null) {
            $this->assertNull($warning);
            return;
        }
        $this->assertNotNull($warning);
        $this->assertStringContainsString($expected, $warning);
    }

    /** @test */
    public function xdebug_3_is_turned_off_with_its_variable_and_xdebug_2_is_not(): void
    {
        $this->assertStringContainsString('XDEBUG_MODE=off', (string) $this->probe(true, '3.1.6', ['debug'], null, '')->warning());
        $this->assertStringNotContainsString('XDEBUG_MODE', (string) $this->probe(true, '2.9.8', null, null, '')->warning());
    }
}
