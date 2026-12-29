<?php

declare(strict_types=1);

namespace Tests\Doubles;

use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Execution\FlowPlan;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Execution\Process\ProcessTerminator;
use Wtyd\Alfil\Execution\Process\ProcessTree;
use Wtyd\Alfil\Execution\Process\ProcessTreeFactory;
use Wtyd\Alfil\Output\NullOutputHandler;
use Wtyd\Alfil\Output\OutputHandler;
use Wtyd\Alfil\Utils\GitStagerInterface;

/**
 * Runs its jobs for real, on a clock ahead of the real one: a limit of seconds,
 * or the time a job has to end after SIGTERM, goes by without waiting for it.
 *
 * The pool keeps the real clock, for the start of its jobs and for ending them.
 * In parallel only the jobs that start before the clock moves can be timed.
 */
final class ClockedFlowExecutor extends FlowExecutor
{
    /** @var callable():float */
    private $clock;

    /** One for each pass of `--repeat`. */
    private int $runs = 0;

    /** @param callable(int):float $ahead seconds, asked with the number of the run each time the clock is read */
    public function __construct(callable $ahead, ?OutputHandler $outputHandler = null, ?GitStagerInterface $gitStager = null)
    {
        parent::__construct($outputHandler ?? new NullOutputHandler(), $gitStager);
        $this->clock = function () use ($ahead): float {
            return microtime(true) + $ahead($this->runs);
        };
        $this->setClock($this->clock);
    }

    public function execute(FlowPlan $plan, bool $dryRun = false): FlowResult
    {
        $this->runs++;

        return parent::execute($plan, $dryRun);
    }

    protected function createTerminator(): ProcessTerminator
    {
        return new class ((new ProcessTreeFactory())->create(), $this->clock) extends ProcessTerminator {
            /** @var callable():float */
            private $clock;

            public function __construct(ProcessTree $tree, callable $clock)
            {
                parent::__construct($tree);
                $this->clock = $clock;
            }

            protected function now(): float
            {
                return ($this->clock)();
            }
        };
    }
}
