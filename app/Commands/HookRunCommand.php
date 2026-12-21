<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\App\Commands\Concerns\EmitsStderr;
use Wtyd\Alfil\App\Commands\Concerns\WarnsAboutXdebug;
use Wtyd\Alfil\Hooks\HookRunner;

/**
 * Thin CLI adapter for `githooks hook:run <event>`. Phase 3 reduces handle()
 * to a single delegate call: parse + validate + run live in {@see HookRunner::runEvent()}.
 */
class HookRunCommand extends Command
{
    use EmitsStderr;
    use WarnsAboutXdebug;

    protected $signature = 'hook:run
                            {event : The git hook event (e.g. pre-commit, pre-push)}
                            {hookArgs?* : Positional arguments Git passes to the hook (e.g. the commit-msg file path)}
                            {--config= : Path to configuration file}';

    protected $description = 'Execute all flows/jobs associated with a git hook event. Called by the hook script.';

    private HookRunner $runner;

    public function __construct(HookRunner $runner)
    {
        parent::__construct();
        $this->runner = $runner;
    }

    public function handle(): int
    {
        /** @var string[] $hookArgs */
        $hookArgs = (array) $this->argument('hookArgs');

        $this->warnAboutXdebug();

        return $this->runner->runEvent(
            strval($this->argument('event')),
            strval($this->option('config')),
            $this->output,
            $hookArgs
        );
    }
}
