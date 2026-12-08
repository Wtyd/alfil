<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Wtyd\Alfil\App\Commands\Concerns\ValidatesUnknownOptionsBeforeDashDash;

/**
 * @SuppressWarnings(PHPMD)
 */
class ValidatesUnknownOptionsBeforeDashDashCommandDouble
{
    use ValidatesUnknownOptionsBeforeDashDash;

    private InputDefinition $definition;

    protected ?InputInterface $input = null;

    /** @var string[] */
    public array $errLines = [];

    /**
     * The definition mirrors the real commands: the `command` argument Symfony
     * merges in, one argument of the command's own (`name`, or a variadic
     * `names`), options that take a value and flags that do not.
     *
     * @param array<string,?string> $knownOptions name => shortcut|null
     * @param string[] $flags names of the options that accept no value
     * @param string[] $negatable names of the flags that also exist as `--no-<name>`
     */
    public function __construct(array $knownOptions = [], array $flags = [], bool $variadic = false, array $negatable = [])
    {
        $this->definition = new InputDefinition();
        $this->definition->addArgument(new InputArgument('command', InputArgument::REQUIRED));
        $this->definition->addArgument($variadic
            ? new InputArgument('names', InputArgument::IS_ARRAY)
            : new InputArgument('name', InputArgument::OPTIONAL));
        foreach ($knownOptions as $name => $shortcut) {
            $this->definition->addOption(
                new InputOption($name, $shortcut, InputOption::VALUE_OPTIONAL)
            );
        }
        foreach ($flags as $name) {
            $this->definition->addOption(new InputOption($name, null, InputOption::VALUE_NONE));
        }
        foreach ($negatable as $name) {
            $this->definition->addOption(new InputOption($name, null, InputOption::VALUE_NEGATABLE));
        }
    }

    public function getDefinition(): InputDefinition
    {
        return $this->definition;
    }

    public function error(string $message): void
    {
        $this->errLines[] = $message;
    }

    /**
     * Drive the concern with a synthetic input. The first element of $argv is
     * the binary name (matches ArgvInput convention); ArgvInput strips it
     * internally.
     *
     * @param string[] $argv
     */
    public function call(array $argv): bool
    {
        $this->input = new ArgvInput($argv);
        return $this->assertNoUnknownOptionsBeforeDashDash();
    }

    /**
     * @param string[] $argv
     */
    public function callDashDashCheck(array $argv): bool
    {
        $this->input = new ArgvInput($argv);
        return $this->inputContainsDashDashSeparator();
    }
}
