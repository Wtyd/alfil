<?php

declare(strict_types=1);

namespace Tests\Unit\Build;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Build\Build;

class BuildTest extends UnitTestCase
{
    /**
     * @test
     *
     * Two tiers: PHP 7.4 and 8.0 take the build in `builds/php7.4/`, 8.1 and
     * later the one in `builds/`. Each PHP the suite runs on checks its own:
     * swapped, the 7.4 projects would be given a binary they cannot run.
     */
    public function the_build_of_the_running_php_is_the_one_of_its_tier(): void
    {
        $tier = PHP_VERSION_ID < 80100 ? 'builds/php7.4/' : 'builds/';
        $build = new Build();

        $this->assertSamePath($tier, $build->getBuildPath());
        $this->assertSamePath($tier . 'alfil', $build->getBinary());
    }
}
