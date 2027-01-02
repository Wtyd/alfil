<?php

namespace Tests\Utils\Traits;

use Illuminate\Contracts\Console\Kernel;
use LaravelZero\Framework\Bootstrap\RegisterProviders;
use Tests\Doubles\HookInstallerFake;
use Tests\Doubles\HookStatusInspectorFake;
use Tests\Doubles\ToolDetectorFake;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Configuration\ToolDetector;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Hooks\HookStatusInspector;
use Wtyd\Alfil\Hooks\HooksDirectory;
use Wtyd\Alfil\Jobs\JobRegistry;
use Wtyd\Alfil\Utils\Printer;
use Wtyd\Alfil\Utils\Storage;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        self::assertNotInsideRecursivePhpunit();

        $app = require getcwd() . '/bootstrap/app.php';

        // The commands are created inside bootstrap(): Laravel Zero's Kernel asks
        // for Artisan there, to set the default command, and each command takes
        // what it depends on in its constructor. A setUp() comes too late. So the
        // doubles go in between: once the providers have registered theirs, and
        // before anything is resolved.
        $replaced = false;
        $app->afterBootstrapping(RegisterProviders::class, function ($app) use (&$replaced) {
            self::replaceWhatTheCommandsDependOn($app);
            $replaced = true;
        });

        $app->make(Kernel::class)->bootstrap();

        if (!$replaced) {
            throw new \RuntimeException(
                'The application booted without the doubles of the tests: the step they hang from ('
                . RegisterProviders::class . ') did not run. The commands would work on the real repository.'
            );
        }

        return $app;
    }

    /**
     * The doubles and the roots every command of the suite works with.
     *
     * Here and not in a provider of the application: the .phar carries app/
     * and config/, and does not carry tests/.
     *
     * @param \Illuminate\Contracts\Foundation\Application $app
     */
    private static function replaceWhatTheCommandsDependOn($app): void
    {
        // Same relative root the other fakes use, so a command that looks the
        // configuration up (conf:check, hook) finds the one the test built in
        // its folder instead of the project's own qa/alfil.php.
        $app->singleton(ConfigurationParser::class, function ($app) {
            return new ConfigurationParser(SystemTestCase::TESTS_PATH, $app->make(JobRegistry::class));
        });
        $app->singleton(HookInstaller::class, HookInstallerFake::class);
        $app->singleton(HookStatusInspector::class, HookStatusInspectorFake::class);
        $app->singleton(HooksDirectory::class, function () {
            return new HooksDirectory(SystemTestCase::TESTS_PATH);
        });
        $app->singleton(ToolDetector::class, ToolDetectorFake::class);
        // The suite asserts on what the commands print; left to itself the
        // Printer would colour or not depending on phpunit's stdout and CI.
        $app->bind(Printer::class, function () {
            return new Printer(false);
        });
        // The commands that write through Storage (hook, hook:clean, conf:init)
        // do it in the folder of the process too, on a disk of their own.
        Storage::$disk = 'testing';
        $app['config']->set('filesystems.disks.testing', [
            'driver' => 'local',
            'root' => getcwd() . '/' . SystemTestCase::TESTS_PATH,
            'links' => 'skip',
        ]);
    }

    /**
     * Fail-safe against the BUG-21 fork-bomb pattern: if our PHPUnit invocation
     * is itself a *child* of another PHPUnit invocation (because something in
     * the suite spawned `vendor/bin/phpunit` via
     * `FlowExecutor`, which uses `Process::fromShellCommandLine()` with
     * `setTimeout(null)` and runs outside
     * any process fake), abort the child immediately. This
     * caps the recursion at depth 1 and prevents the OOM cascade observed on
     * 2026-05-28 (see `incidente-fork-bomb/INFORME.md`).
     */
    private static function assertNotInsideRecursivePhpunit(): void
    {
        $self = (string) getmypid();
        $parent = getenv('ALFIL_PHPUNIT_GUARD_PID');

        if ($parent !== false && $parent !== '' && $parent !== $self) {
            fwrite(
                STDERR,
                "\n[ALFIL_PHPUNIT_GUARD] Recursive PHPUnit invocation detected "
                . "(parent PID {$parent}, this PID {$self}). Aborting to prevent fork-bomb cascade.\n"
            );
            exit(99);
        }

        putenv('ALFIL_PHPUNIT_GUARD_PID=' . $self);
        $_ENV['ALFIL_PHPUNIT_GUARD_PID'] = $self;
        $_SERVER['ALFIL_PHPUNIT_GUARD_PID'] = $self;
    }
}
