<?php

namespace Wtyd\Alfil\App\Commands;

use LaravelZero\Framework\Commands\Command;
use Wtyd\Alfil\Hooks;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Utils\Printer;
use Wtyd\Alfil\Utils\Storage;

class CleanHookCommand extends Command
{
    protected $signature = 'hook:clean
                            {hook=pre-commit}
                            {--legacy : Clean a single hook from .git/hooks/ instead of cleaning the hooks directory}';

    protected $description = 'Remove installed hooks. By default removes the hooks in .alfil/hooks/ (and in .githooks/) and unsets core.hooksPath.';

    protected Printer $printer;

    private HookInstaller $installer;

    public function __construct(Printer $printer, HookInstaller $installer)
    {
        parent::__construct();
        $this->printer = $printer;
        $this->installer = $installer;
    }

    public function handle()
    {
        if ($this->option('legacy')) {
            return $this->handleLegacy();
        }

        return $this->handleV3();
    }

    private function handleV3(): int
    {
        $outcome = $this->installer->clean();

        if ($outcome['kept'] !== []) {
            $this->printer->success(
                'Hooks removed and core.hooksPath unset. ' . $this->name($outcome['kept']) . ' kept: it holds other files'
            );
            return 0;
        }
        if ($outcome['removed'] !== []) {
            $this->printer->success('Hooks directory ' . $this->name($outcome['removed']) . ' removed and core.hooksPath unset');
            return 0;
        }

        $this->printer->success('No hooks directory to remove. core.hooksPath unset');
        return 0;
    }

    /**
     * @param string[] $directories
     */
    private function name(array $directories): string
    {
        return implode(' and ', array_map(static function (string $directory): string {
            return "$directory/";
        }, $directories));
    }

    private function handleLegacy(): int
    {
        $hook = strval($this->argument('hook'));

        if (!Hooks::validate($hook)) {
            $this->printer->error("'$hook' is not a valid git hook. Available hooks are:");
            $this->printer->error(implode(', ', Hooks::HOOKS));
            return 1;
        }

        $file = ".git/hooks/$hook";
        if (!Storage::exists($file)) {
            $this->printer->warning("The hook $hook cannot be deleted because it cannot be found");
            return 1;
        }

        if (Storage::delete($file)) {
            $this->printer->success("Hook $hook has been deleted");
            return 0;
        }

        $this->printer->error("Could not delete $hook hook");
        return 1;
    }
}
