<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use Tests\Unit\Windows\WindowsSandbox;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Utils\ComposerUpdater;

class ComposerUpdaterTest extends UnitTestCase
{
    use WindowsSandbox;

    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $this->removeSandbox();
    }

    /** @test */
    function pathToBuild_returns_empty_string_for_php_81_or_higher()
    {
        if (version_compare(phpversion(), '8.1.0', '<')) {
            $this->markTestSkipped('Requires PHP >= 8.1 to test this path');
        }

        $this->assertSame('', ComposerUpdater::pathToBuild());
    }

    /** @test */
    function pathToBuild_returns_php74_for_versions_between_74_and_81()
    {
        if (version_compare(phpversion(), '8.1.0', '>=') || version_compare(phpversion(), '7.4.0', '<')) {
            $this->markTestSkipped('Requires PHP >= 7.4 and < 8.1 to test this path');
        }

        $this->assertSame('php7.4', ComposerUpdater::pathToBuild());
    }

    /** @test */
    function pathToBuild_does_not_throw_for_current_php_version()
    {
        // Current PHP is always >= 7.4 in our environment, so this should not throw
        $result = ComposerUpdater::pathToBuild();

        $this->assertIsString($result);
        $this->assertContains($result, ['', 'php7.4']);
    }

    /**
     * @test
     * @dataProvider whatIsInVendorBin
     *
     * Composer always puts there the build for 8.1. Below that version the one
     * for 7.4 takes its place; written through a link, it would be the package
     * that ends up with it.
     */
    function phpOldVersions_leaves_in_vendor_bin_the_build_this_php_can_run(string $found)
    {
        chdir($this->makeSandbox('composer-updater'));
        $this->write('vendor/wtyd/alfil/builds/php7.4/alfil', 'build for 7.4');
        $package = $this->write('vendor/wtyd/alfil/builds/alfil', 'build for 8.1');
        $binary = $this->write('vendor/bin/alfil', 'proxy of Composer');
        if ($found !== 'a file') {
            unlink($binary);
        }
        if ($found === 'a link' && !@symlink($package, $binary)) {
            $this->markTestSkipped('This system does not let the tests create links.');
        }
        $look = static function () use ($binary, $package): array {
            clearstatcache();
            return [
                'content'    => is_file($binary) ? file_get_contents($binary) : null,
                'link'       => is_link($binary),
                'executable' => is_executable($binary),
                'package'    => file_get_contents($package),
            ];
        };
        $needed = version_compare(PHP_VERSION, '8.1.0', '<');
        $expected = $needed
            ? ['content' => 'build for 7.4', 'link' => false, 'executable' => true, 'package' => 'build for 8.1']
            : $look();
        $this->expectOutputRegex($needed ? '/Alfil was correctly installed/' : '/For php 8.1 or higher is not needed/');

        ComposerUpdater::phpOldVersions();

        $this->assertSame($expected, $look());
    }

    /** @return array<string, string[]> */
    public function whatIsInVendorBin(): array
    {
        return ['a link' => ['a link'], 'a file' => ['a file'], 'nothing' => ['nothing']];
    }

    /**
     * @test
     * 3.x projects call the old name from their composer.json scripts
     * ("Wtyd\\GitHooks\\Utils\\ComposerUpdater::phpOldVersions"); Composer
     * resolves it through the autoloader, so it has to load and expose the
     * same static entry point until 5.0.
     */
    function the_3x_class_name_still_resolves_to_the_updater()
    {
        $legacy = 'Wtyd\GitHooks\Utils\ComposerUpdater';

        $this->assertTrue(class_exists($legacy));
        $this->assertTrue(is_subclass_of($legacy, ComposerUpdater::class));
        $this->assertTrue(is_callable([$legacy, 'phpOldVersions']));
        $this->assertSame(ComposerUpdater::pathToBuild(), $legacy::pathToBuild());
    }
}
