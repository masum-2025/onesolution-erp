<?php

namespace App\Platform\Install;

use App\Platform\Install\Console\InstallCommand;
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
            $this->commands([InstallCommand::class]);
        }
    }
}
