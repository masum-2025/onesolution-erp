<?php

namespace Modules\OnlineExam\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\OnlineExam\Console\EndOverdueAttempts;
use Modules\OnlineExam\Events\ResultReady;
use Modules\OnlineExam\Events\TestPublished;
use Modules\OnlineExam\Listeners\TellOnlineExam;

/**
 * Online exams: a question bank per class and subject, timed tests that
 * students take in the portal, auto-marking, results to families, and
 * marks into an exam paper. Reads Education through its AcademicDirectory.
 */
class OnlineExamServiceProvider extends ServiceProvider
{
    /** Writes a person may send a minute (questions, tests, marks). */
    private const WRITES_PER_MINUTE = 60;

    /** Answers a student may save a minute (one per question, retries after a dropped network). */
    private const ANSWERS_PER_MINUTE = 120;

    /** Images a person may upload a minute. */
    private const UPLOADS_PER_MINUTE = 20;

    public function register(): void
    {
        $this->commands([EndOverdueAttempts::class]);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'online_exam');

        RateLimiter::for('online-exam-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('online-exam-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('online-exam-answers', fn (Request $request) => Limit::perMinute(self::ANSWERS_PER_MINUTE)
            ->by('online-exam-answers:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('online-exam-uploads', fn (Request $request) => Limit::perMinute(self::UPLOADS_PER_MINUTE)
            ->by('online-exam-uploads:'.($request->user()?->getKey() ?? $request->ip())));

        Event::listen(TestPublished::class, [TellOnlineExam::class, 'published']);
        Event::listen(ResultReady::class, [TellOnlineExam::class, 'resultReady']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('online-exam:end-overdue')->everyMinute()->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
