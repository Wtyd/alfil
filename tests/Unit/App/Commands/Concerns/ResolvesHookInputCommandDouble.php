<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands\Concerns;

use Illuminate\Container\Container;
use Tests\Doubles\StdinReaderFake;
use Wtyd\Alfil\App\Commands\Concerns\AssertsExecutionModeFlagsExclusive;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesHookEventFlag;
use Wtyd\Alfil\App\Commands\Concerns\ResolvesHookInput;
use Wtyd\Alfil\Execution\InputFilesResolution;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * @SuppressWarnings(PHPMD)
 */
class ResolvesHookInputCommandDouble
{
    use AssertsExecutionModeFlagsExclusive;
    use ResolvesHookEventFlag;
    use ResolvesHookInput;

    /** @var array<string, mixed> */
    public array $options = [];

    /** @var string[] */
    public array $errLines = [];

    public StdinReaderFake $stdin;

    public function __construct(string $stdin)
    {
        $this->stdin = new StdinReaderFake($stdin);
    }

    /**
     * @param mixed|null $name
     * @return mixed|null
     */
    public function option(string $name = null)
    {
        return $this->options[$name] ?? null;
    }

    public function hasOption(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }

    public function getLaravel(): Container
    {
        $container = new Container();
        $container->instance(StdinReader::class, $this->stdin);

        return $container;
    }

    public function getOutput(): object
    {
        $errLinesRef = &$this->errLines;
        $errorStyle = new class ($errLinesRef) {
            /** @var string[] */
            private array $sink;
            public function __construct(array &$sink)
            {
                $this->sink = &$sink;
            }
            public function writeln(string $message): void
            {
                $this->sink[] = $message;
            }
        };
        return new class ($errorStyle) {
            private object $err;
            public function __construct(object $err)
            {
                $this->err = $err;
            }
            public function getErrorStyle(): object
            {
                return $this->err;
            }
        };
    }

    /**
     * @return array{event: string, silent: bool, agent: string}|null
     */
    public function call(): ?array
    {
        return $this->resolveAgentHook();
    }

    public function files(): ?InputFilesResolution
    {
        return $this->hookInputFiles();
    }
}
