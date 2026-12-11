<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Hooks;

class HookStatusReport
{
    private bool $hooksPathConfigured;

    private string $hooksPathValue;

    /** @var HookEventStatus[] */
    private array $events;

    private string $directory;

    private bool $legacy;

    private bool $leftover;

    /**
     * @param HookEventStatus[] $events
     * @param string $directory the hooks directory in use, relative to the project
     * @param bool $legacy that directory is the pre-4.1 `.githooks`
     * @param bool $leftover `.githooks` still holds hooks while `.alfil/hooks` is in use
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Facts of a value object, resolved by the inspector.
     */
    public function __construct(
        bool $hooksPathConfigured,
        string $hooksPathValue,
        array $events,
        string $directory = HooksDirectory::CURRENT,
        bool $legacy = false,
        bool $leftover = false
    ) {
        $this->hooksPathConfigured = $hooksPathConfigured;
        $this->hooksPathValue = $hooksPathValue;
        $this->events = $events;
        $this->directory = $directory;
        $this->legacy = $legacy;
        $this->leftover = $leftover;
    }

    public function isHooksPathConfigured(): bool
    {
        return $this->hooksPathConfigured;
    }

    public function getHooksPathValue(): string
    {
        return $this->hooksPathValue;
    }

    /** @return HookEventStatus[] */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function getDirectory(): string
    {
        return $this->directory;
    }

    public function isLegacyDirectory(): bool
    {
        return $this->legacy;
    }

    public function hasLegacyLeftover(): bool
    {
        return $this->leftover;
    }
}
