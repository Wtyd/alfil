<?php

declare(strict_types=1);

namespace Wtyd\Alfil\App\Commands\Concerns;

use Wtyd\Alfil\Output\OutputFormats;
use Wtyd\Alfil\Utils\XdebugProbe;

/**
 * One stderr line when Xdebug slows the run down. Not with
 * --format=agent-hook: there stderr is the agent's feedback, and the agent
 * can do nothing about the PHP that runs the hook.
 *
 * Requires the consuming class to use EmitsStderr.
 */
trait WarnsAboutXdebug
{
    private function warnAboutXdebug(): void
    {
        if ($this->hasOption('format') && OutputFormats::isAgentHook(strval($this->option('format')))) {
            return;
        }

        $warning = app(XdebugProbe::class)->warning();
        if ($warning !== null) {
            $this->emitStderr($warning);
        }
    }
}
