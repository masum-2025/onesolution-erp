<?php

namespace Modules\LessonPlans\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Syllabus and lesson plan: lessons and topics of a subject for a class,
 * planned and taught days per section, progress for the head, what was
 * taught for families. Reads Education through its AcademicDirectory and,
 * when on, lectures through their Classwork service.
 */
class LessonPlansServiceProvider extends ServiceProvider
{
    /** Writes a person may send a minute (syllabus lines, days, ticks). */
    private const WRITES_PER_MINUTE = 120;

    /** Files a person may upload a minute. */
    private const UPLOADS_PER_MINUTE = 20;

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'lesson_plans');

        RateLimiter::for('lesson-plans-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('lesson-plans-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('lesson-plans-uploads', fn (Request $request) => Limit::perMinute(self::UPLOADS_PER_MINUTE)
            ->by('lesson-plans-uploads:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
