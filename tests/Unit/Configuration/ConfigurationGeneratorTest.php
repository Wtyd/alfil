<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Unit\Windows\WindowsSandbox;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationGenerator;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Jobs\JobRegistry;

/**
 * Direct coverage for the `conf:init` interactive generator (no test existed).
 * The generated string is evaluated as real PHP so the asserts pin the
 * structure a user would actually load — the escaped ConcatOperandRemoval
 * mutant on the job-name prefix (ConfigurationGenerator:73) collapses every
 * job into a duplicate '_src' key, leaving a single-job config.
 */
class ConfigurationGeneratorTest extends UnitTestCase
{
    use WindowsSandbox;

    protected function tearDown(): void
    {
        $this->removeSandbox();
        parent::tearDown();
    }

    /** @test */
    public function generated_config_declares_one_typed_job_per_tool_wired_into_the_flow(): void
    {
        $content = (new ConfigurationGenerator())->generate(['phpstan', 'phpcs'], ['src'], ['pre-commit']);

        $config = $this->evaluateGenerated($content);

        $this->assertSame(['phpstan_src', 'phpcs_src'], array_keys($config['jobs']));
        $this->assertSame(['phpstan_src', 'phpcs_src'], $config['flows']['qa']['jobs']);
        $this->assertSame('phpstan', $config['jobs']['phpstan_src']['type']);
        $this->assertSame('phpcs', $config['jobs']['phpcs_src']['type']);
    }

    /**
     * `paths` is emitted for every job EXCEPT phpunit, which is driven by its
     * own configuration file. A fixture without phpunit cannot tell that rule
     * from its negation — under the flipped guard phpstan and phpcs silently
     * lose their paths and the generated config analyses nothing.
     *
     * @test
     */
    public function generated_config_gives_paths_to_every_job_but_phpunit(): void
    {
        $content = (new ConfigurationGenerator())->generate(['phpstan', 'phpunit'], ['src'], ['pre-commit']);

        $config = $this->evaluateGenerated($content);

        $this->assertSame(['src'], $config['jobs']['phpstan_src']['paths']);
        $this->assertArrayNotHasKey('paths', $config['jobs']['phpunit_src']);
    }

    /**
     * Two paths, neither of them `src`. The single-path fixture used by the
     * other tests is the `??` fallback AND a one-element array at the same
     * time, so it cannot tell the real value from the default, nor the
     * one-element branch of the array renderer from the multi one.
     *
     * @test
     */
    public function generated_config_names_jobs_after_the_first_path_and_renders_them_all(): void
    {
        $content = (new ConfigurationGenerator())->generate(['phpstan'], ['app', 'lib'], ['pre-commit']);

        $config = $this->evaluateGenerated($content);

        $this->assertSame(['phpstan_app'], array_keys($config['jobs']));
        $this->assertSame(['app', 'lib'], $config['jobs']['phpstan_app']['paths']);
    }

    /** @test */
    public function generated_config_maps_each_hook_event_to_the_qa_flow(): void
    {
        $content = (new ConfigurationGenerator())->generate(['phpstan'], ['src'], ['pre-commit', 'pre-push']);

        $config = $this->evaluateGenerated($content);

        $this->assertSame(['pre-commit' => ['qa'], 'pre-push' => ['qa']], $config['hooks']);
    }

    /**
     * Every tool `conf:init` can offer, all of them accepted. The one complaint
     * left out is not about what is written: PHPStan's workers do not fit in the
     * single process the generated flow starts with.
     *
     * @test
     */
    public function the_configuration_of_every_tool_is_read_back_without_a_complaint(): void
    {
        $registry = new JobRegistry();
        $tools = array_values(array_filter($registry->supportedTypes(), static function (string $type) use ($registry) {
            return $registry->getDefaultExecutable($type) !== '';
        }));
        $this->makeSandbox('alfil-generated');
        $this->write('.alfil/alfil.php', (new ConfigurationGenerator())->generate($tools, ['src'], ['pre-commit']));

        $result = (new ConfigurationParser($this->sandbox))->parse();
        $complaints = array_merge($result->getValidation()->getErrors(), $result->getValidation()->getWarnings());

        $this->assertSame([], preg_grep("/: neon-workers=\d+ exceeds the flow's processes /", $complaints, PREG_GREP_INVERT));
        $this->assertCount(count($tools), $result->getJobs());
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateGenerated(string $phpContent): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'genconf_');
        file_put_contents($tmp, $phpContent);
        try {
            $config = require $tmp;
            $this->assertIsArray($config, 'generated content must evaluate to a config array');
            return $config;
        } finally {
            @unlink($tmp);
        }
    }
}
