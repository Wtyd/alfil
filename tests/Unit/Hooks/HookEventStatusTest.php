<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Hooks\HookEventStatus;

class HookEventStatusTest extends UnitTestCase
{
    /** @test The wither returns a flagged copy and leaves the original as it was. */
    public function with_removed_binary_call_does_not_mutate_the_original(): void
    {
        $original = new HookEventStatus('pre-commit', HookEventStatus::STATUS_SYNCED, true, ['qa']);

        $flagged = $original->withRemovedBinaryCall();

        $this->assertSame([false, true], [$original->callsRemovedBinary(), $flagged->callsRemovedBinary()]);
    }
}
