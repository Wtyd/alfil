<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;
use Tests\Utils\Traits\MergeInProgressTrait;

/**
 * 4.2 — while a merge is being committed, the binary reviews what the merge
 * itself changes. Up to 4.1 it reviewed everything the other branch brought.
 *
 * @group release
 */
class MergeFilesReleaseTest extends ReleaseTestCase
{
    use MergeInProgressTrait;

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox();
        parent::tearDown();
    }

    /** @test */
    public function phar_reviews_only_what_the_merge_changes(): void
    {
        $alfil = escapeshellarg((string) realpath($this->alfil));
        $this->mergeInProgress();

        $report = json_decode((string) shell_exec("$alfil flow qa --fast --format=json 2>stderr.txt"), true);

        $this->assertSame(['src/conflict.php'], $report['jobs'][0]['paths']);
        $this->assertStringContainsString('Merge in progress: 1 of 2', (string) file_get_contents('stderr.txt'));
    }
}
