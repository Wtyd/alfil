<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Jobs;

class PhpcpdJob extends JobAbstract
{
    public const SUPPORTS_FAST = false;

    protected const ARGUMENT_MAP = [
        'exclude'      => ['flag' => '--exclude', 'type' => 'repeat'],
        'min-lines'    => ['type' => 'key_value'],
        'min-tokens'   => ['type' => 'key_value'],
        // phpcpd-next only: the ledger of accepted duplication and a framework preset.
        'acknowledged' => ['type' => 'key_value'],
        'preset'       => ['type' => 'key_value'],
        'paths'        => ['type' => 'paths'],
    ];

    public static function getDefaultExecutable(): string
    {
        return 'phpcpd';
    }
}
