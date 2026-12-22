<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\AbandonedPhpcpd;
use Wtyd\Alfil\Configuration\ConfigurationResult;
use Wtyd\Alfil\Configuration\Deprecation;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Configuration\ValidationResult;

/**
 * FEAT-47 · conf:check warns when a phpcpd job would run the abandoned
 * sebastian/phpcpd. Factors: installed.json (Composer 2 · Composer 1 · absent ·
 * not JSON · without the package · with phpcpd-next only) × a phpcpd job in the
 * configuration (yes · no).
 */
class AbandonedPhpcpdTest extends UnitTestCase
{
    private string $installedJson = '';

    protected function tearDown(): void
    {
        if ($this->installedJson !== '' && is_file($this->installedJson)) {
            unlink($this->installedJson);
        }
        parent::tearDown();
    }

    public function decisionTable(): array
    {
        $sebastian = ['name' => 'sebastian/phpcpd', 'version' => '6.0.3'];
        $next = ['name' => 'phpcpd-next/phpcpd', 'version' => '2.0.1'];
        $other = ['name' => 'phpstan/phpstan', 'version' => '2.1.0'];

        return [
            'Composer 2, sebastian, phpcpd job'      => [json_encode(['packages' => [$other, $sebastian]]), 'phpcpd', true],
            'Composer 1, sebastian, phpcpd job'      => [json_encode([$other, $sebastian]), 'phpcpd', true],
            'sebastian, but no phpcpd job'           => [json_encode(['packages' => [$sebastian]]), 'phpstan', false],
            'phpcpd-next only'                       => [json_encode(['packages' => [$next]]), 'phpcpd', false],
            'neither package'                        => [json_encode(['packages' => [$other]]), 'phpcpd', false],
            'no installed.json'                      => [null, 'phpcpd', false],
            'installed.json that is not JSON'        => ['{"packages": [', 'phpcpd', false],
            'installed.json that is a scalar'        => ['"x"', 'phpcpd', false],
        ];
    }

    /**
     * @test
     * @dataProvider decisionTable
     */
    public function it_warns_only_when_a_phpcpd_job_would_run_sebastian_phpcpd(
        ?string $installed,
        string $jobType,
        bool $expected
    ): void {
        $this->installedJson = (string) tempnam(sys_get_temp_dir(), 'installed');
        if ($installed === null) {
            unlink($this->installedJson);
        } else {
            file_put_contents($this->installedJson, $installed);
        }

        $deprecation = (new AbandonedPhpcpd())->deprecation($this->config($jobType), $this->installedJson);

        if (!$expected) {
            $this->assertNull($deprecation);
            return;
        }
        $this->assertNotNull($deprecation);
        $this->assertSame([
            'job'            => '',
            'oldKey'         => 'sebastian/phpcpd',
            'newKey'         => 'phpcpd-next/phpcpd',
            'removalVersion' => '',
            'kind'           => Deprecation::KIND_PACKAGE_REPLACED,
        ], $deprecation->toArray());
        $this->assertSame(
            "Deprecated: 'sebastian/phpcpd' is abandoned. Its maintained successor 'phpcpd-next/phpcpd' "
            . 'installs the same binary, so the jobs keep working after the swap.',
            $deprecation->getWarningMessage()
        );
    }

    private function config(string $jobType): ConfigurationResult
    {
        $validation = new ValidationResult();
        $jobs = ['job' => new JobConfiguration('job', $jobType, ['paths' => ['src']])];

        return new ConfigurationResult('alfil.php', OptionsConfiguration::fromArray([], $validation), $jobs, [], null, $validation);
    }
}
