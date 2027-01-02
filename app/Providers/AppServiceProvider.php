<?php

namespace Wtyd\Alfil\App\Providers;

use Illuminate\Support\ServiceProvider;
use Wtyd\Alfil\Container\RegisterBindings;
use Wtyd\Alfil\Output\Diagnostics\DiagnosticsCollector;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // fdasdfas
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $register = new RegisterBindings();
        $register->register();

        // For php 7.1 self-update
        // $this->app->bind(Humbug\SelfUpdate\Updater::class, App\Updater\Updater::class);

        // Bind my custom BuildCommand
        $this->app->bind(
            \LaravelZero\Framework\Commands\BuildCommand::class,
            \Wtyd\Alfil\App\Commands\Zero\BuildCommand::class
        );

        // Feed the runtime diagnostics block (FEAT-14) the same version source
        // as `--version` (app('git.version'), stamped into the .phar by the
        // build). Without this the collector falls back to PrettyVersions, which
        // reports 'unknown' when githooks runs as a distributed dependency.
        $this->app->bind(DiagnosticsCollector::class, function () {
            return new DiagnosticsCollector(null, null, (string) config('app.version'));
        });
    }
}
