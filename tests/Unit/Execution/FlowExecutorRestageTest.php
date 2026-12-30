<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Tests\Utils\TestCase\UnitTestCase;
use Tests\Doubles\GitStagerFake;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Configuration\OptionsConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Jobs\PhpcbfJob;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;

class FlowExecutorRestageTest extends UnitTestCase
{
    /** @test */
    public function it_restages_files_when_a_job_applies_a_fix()
    {
        $stager = new GitStagerFake();
        $executor = new FlowExecutor(new NullOutputHandler(), $stager);

        // phpcbf with exit 1 = fix applied. Use a script that exits with 1.
        $job = new PhpcbfJob(new JobConfiguration('phpcbf_test', 'phpcbf', [
            'executable-path' => 'exit 1 && echo',
            'paths' => ['/dev/null'],
        ]));

        $plan = new FlowPlan('test', [$job], new OptionsConfiguration());
        $executor->execute($plan);

        $this->assertTrue($stager->wasCalled(), 'GitStager should be called when fix is applied');
    }

    /**
     * @test
     * What was staged before the jobs ran is what tells the fixes of the run
     * from the rest: without it the re-stage would also take the edits the
     * author left out of the commit.
     */
    public function it_restages_against_what_was_staged_before_the_jobs_ran()
    {
        $stager = new GitStagerFake();
        $stager->setStagedFiles(['src/Fixed.php' => 'as it was staged']);
        $executor = new FlowExecutor(new NullOutputHandler(), $stager);

        $job = new PhpcbfJob(new JobConfiguration('phpcbf_test', 'phpcbf', [
            'executable-path' => 'exit 1 && echo',
            'paths' => ['/dev/null'],
        ]));

        $executor->execute(new FlowPlan('test', [$job], new OptionsConfiguration()));

        $this->assertSame([['src/Fixed.php' => 'as it was staged']], $stager->getSnapshotsReceived());
    }

    /** @test */
    public function it_does_not_restage_when_no_fix_applied()
    {
        $stager = new GitStagerFake();
        $executor = new FlowExecutor(new NullOutputHandler(), $stager);

        $job = new CustomJob(new JobConfiguration('ok_job', 'custom', [
            'script' => 'echo ok',
        ]));

        $plan = new FlowPlan('test', [$job], new OptionsConfiguration());
        $executor->execute($plan);

        $this->assertFalse($stager->wasCalled(), 'GitStager should NOT be called when no fix applied');
    }

    /** @test */
    public function it_does_not_restage_when_no_stager_injected()
    {
        // FlowExecutor without GitStager (null) should not crash
        $executor = new FlowExecutor(new NullOutputHandler(), null);

        $job = new PhpcbfJob(new JobConfiguration('phpcbf_test', 'phpcbf', [
            'executable-path' => 'exit 1 && echo',
            'paths' => ['/dev/null'],
        ]));

        $plan = new FlowPlan('test', [$job], new OptionsConfiguration());
        $result = $executor->execute($plan);

        // Should not crash, job should still be treated as success (fix applied)
        $this->assertTrue($result->isSuccess());
    }
}
