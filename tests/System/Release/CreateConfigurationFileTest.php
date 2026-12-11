<?php

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * @group release
 */
class CreateConfigurationFileTest extends ReleaseTestCase
{
    public function tearDown(): void
    {
        shell_exec("git checkout -- 'qa/*'");
        @unlink('githooks.php');
        @unlink('alfil.php');
        // conf:init creates .alfil/alfil.php since 4.1, in this repository's
        // own root: left behind, it would be read before qa/alfil.php.
        @unlink('.alfil/alfil.php');
        @rmdir('.alfil');
        parent::tearDown();
    }

    /** @test */
    function it_creates_the_configuration_file_and_returns_exit_code_0()
    {
        $this->deleteDirStructure('./vendor/wtyd');
        @unlink('githooks.php');
        @unlink('alfil.php');
        @unlink('githooks.yml');
        @unlink('qa/alfil.php');
        @unlink('qa/githooks.php');
        @unlink('qa/githooks.yml');

        $this->configurationFileBuilder
                ->setName('alfil.dist.php')
                ->buildInFileSystem('./vendor/wtyd/alfil/qa/', true);

        passthru("$this->alfil conf:init -n", $exitCode);
        $this->assertStringContainsString('Configuration file .alfil/alfil.php has been created', $this->getActualOutput());
        $this->assertEquals(0, $exitCode);
        $this->assertFileExists('.alfil/alfil.php');
        $this->assertFileDoesNotExist('alfil.php');

        $this->deleteDirStructure('vendor/wtyd');
    }

    /** @test */
    function it_creates_config_interactively_when_tools_detected()
    {
        @unlink('githooks.php');
        @unlink('alfil.php');
        @unlink('githooks.yml');
        @unlink('qa/alfil.php');
        @unlink('qa/githooks.php');
        @unlink('qa/githooks.yml');

        // stdin closed: `conf:init` prompts when it has a terminal to prompt
        // on, and a local run of the suite would sit there for ever. CI never
        // has one, which is why this only bites in local runs.
        passthru("$this->alfil conf:init < /dev/null", $exitCode);

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString('created with', $this->getActualOutput());
        $this->assertFileExists('.alfil/alfil.php');
    }

    /** @test */
    function it_not_creates_configuration_file_when_already_exists()
    {
        $this->deleteDirStructure('./vendor/wtyd');
        // Only the file this test writes may exist, or the verdict is this
        // repository's own qa/alfil.php (restored by tearDown).
        @unlink('qa/alfil.php');

        $this->configurationFileBuilder
                ->setName('alfil.php')
                ->buildInFileSystem('./', true);

        $this->configurationFileBuilder
                ->setName('alfil.dist.php')
                ->buildInFileSystem('./vendor/wtyd/alfil/qa/', true);

        // stdin closed: `conf:init` prompts when it has a terminal to prompt
        // on, and a local run of the suite would sit there for ever. CI never
        // has one, which is why this only bites in local runs.
        passthru("$this->alfil conf:init < /dev/null", $exitCode);
        $this->assertStringContainsString('Alfil configuration file already exists', $this->getActualOutput());
        $this->assertEquals(1, $exitCode);
        $this->assertFileExists('alfil.php');

        $this->deleteDirStructure('vendor/wtyd');
    }
}
