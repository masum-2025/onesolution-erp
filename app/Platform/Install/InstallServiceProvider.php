<?php

namespace App\Platform\Install;

use App\Platform\Install\Console\InstallCommand;
use App\Platform\Release\Console\AppUpgrade;
use App\Platform\Release\Console\ReleaseMake;
use App\Platform\Release\Console\ReleaseSql;
use Illuminate\Support\ServiceProvider;

class InstallServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Installation::class, fn ($app) => Installation::at($app->basePath()));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // Install, upgrade and release belong together: the life of a copy of the app.
            $this->commands([InstallCommand::class, AppUpgrade::class, ReleaseMake::class, ReleaseSql::class]);
        }
    }
}
