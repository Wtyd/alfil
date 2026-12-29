<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\GitSandboxTrait;

/**
 * The installation the documentation gives, in a project of its own: Composer
 * puts the package in `vendor/` and calls the updater, and what is left in
 * `vendor/bin/alfil` has to run on this PHP.
 *
 * No network: the package is made with the files of this checkout, and the
 * Composer is the one of the repository.
 *
 * @group release
 */
class ComposerInstallReleaseTest extends ReleaseTestCase
{
    use GitSandboxTrait;

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider namesOfTheUpdater
     *
     * That the updater ran is asked for on its own: with a class that does not
     * load, Composer says so and still exits with 0.
     */
    public function composer_leaves_a_binary_that_this_php_can_run(string $updater): void
    {
        $root = (string) getcwd();
        $version = (string) exec(PHP_BINARY . " $this->alfil --version");
        $this->assertStringStartsWith('Alfil ', $version);
        $this->setUpGitSandbox();
        mkdir('package');
        exec("cp -R '$root/composer.json' '$root/src' '$root/compat' '$root/builds' package/");
        file_put_contents('composer.json', json_encode([
            'repositories' => [
                [
                    'type'    => 'path',
                    'url'     => 'package',
                    'options' => ['reference' => 'none', 'versions' => ['wtyd/alfil' => '1.0.0']],
                ],
                ['packagist.org' => false],
            ],
            'require-dev'  => ['wtyd/alfil' => '*'],
            'scripts'      => ['post-update-cmd' => "$updater::phpOldVersions"],
        ]));

        $isolated = "COMPOSER_HOME='$this->sandboxDir/home' COMPOSER_AUTH='{}' COMPOSER_DISABLE_NETWORK=1";
        exec("$isolated " . PHP_BINARY . " '$root/tools/composer' update --no-interaction --no-audit 2>&1", $said, $exitCode);

        $done = version_compare(PHP_VERSION, '8.1.0', '<')
            ? 'Alfil was correctly installed'
            : 'For php 8.1 or higher is not needed';
        $said = implode("\n", $said);
        $this->assertSame(0, $exitCode, $said);
        $this->assertStringContainsString($done, $said);
        $this->assertSame($version, exec(PHP_BINARY . ' vendor/bin/alfil --version'));
    }

    /** @return array<string, string[]> */
    public function namesOfTheUpdater(): array
    {
        return [
            'the class' => ['Wtyd\Alfil\Utils\ComposerUpdater'],
            'the name of 3.x' => ['Wtyd\GitHooks\Utils\ComposerUpdater'],
        ];
    }
}
