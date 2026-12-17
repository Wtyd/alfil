<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\ExecutionModeEnvironmentTrait;

/**
 * 4.2 — a job knows from its environment what the run compares with.
 *
 * @group release
 */
class ExecutionModeEnvironmentReleaseTest extends ReleaseTestCase
{
    use ExecutionModeEnvironmentTrait;

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /** @test */
    public function phar_tells_its_jobs_the_mode_and_the_base(): void
    {
        $alfil = escapeshellarg((string) realpath($this->alfil));
        $this->repositoryWithChanges();

        shell_exec("$alfil flow qa --fast-branch 2>&1");

        $this->assertSame("fast-branch $this->base", $this->seen());
    }
}
