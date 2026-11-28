<?php

namespace App\Platform\Ai;

use App\Platform\Ai\Contracts\ReadsText;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/** SC-4: the platform's one door to a language model (config/ai.php). */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ReadsText::class, fn () => new ClaudeReader(
            config('ai.api_key'),
            (int) config('ai.timeout', 8),
            (int) config('ai.max_tokens', 1024),
        ));
    }

    public function boot(): void
    {
        // VB-4: the Studio's AI drafts per user and hour (each one is a long, costly reading).
        RateLimiter::for('studio-ai', fn (Request $request) => Limit::perHour(max(1, (int) config('ai.studio.per_hour', 10)))
            ->by('studio-ai:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
