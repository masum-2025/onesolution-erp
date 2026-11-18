<?php

namespace App\Platform\Demo;

use App\Platform\Demo\Console\PrepareDemos;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/** The public product demos (RELEASE-2). */
class DemoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Entering a demo, per address (config demo.per_minute), with a page that says to wait.
        RateLimiter::for('demo-enter', fn (Request $request) => Limit::perMinute((int) config('demo.per_minute'))
            ->by('demo-enter:'.$request->ip())
            ->response(fn (Request $request, array $headers) => response()->view('demo.busy', [], 429, $headers)));

        if ($this->app->runningInConsole()) {
            $this->commands([PrepareDemos::class]);
        }
    }
}
