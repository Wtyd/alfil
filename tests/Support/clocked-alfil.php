<?php

/**
 * Alfil as a process of its own, like `php alfil`, but its clock leaps ten
 * seconds when the file of ALFIL_LEAP_FILE has something written. The tests that
 * check what happens after some seconds use it instead of waiting for them.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Tests\Doubles\ClockedFlowExecutor;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Output\OutputHandler;
use Wtyd\Alfil\Utils\GitStagerInterface;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$leapFile = (string) getenv('ALFIL_LEAP_FILE');
$app->instance(FlowExecutor::class, new ClockedFlowExecutor(static function () use ($leapFile): float {
    clearstatcache(true, $leapFile);

    return is_file($leapFile) && filesize($leapFile) > 0 ? 10.0 : 0.0;
}, $app->make(OutputHandler::class), $app->make(GitStagerInterface::class)));

$input = new ArgvInput();
$status = $kernel->handle($input, new ConsoleOutput());
$kernel->terminate($input, $status);

exit($status);
