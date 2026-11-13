<?php

namespace Modules\Education\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Events\DealWon;
use Modules\Education\Console\PruneUnconfirmedApplications;
use Modules\Education\Events\AdmissionDecided;
use Modules\Education\Export\EducationExporter;
use Modules\Education\Listeners\ApplicationFromCrm;
use Modules\Education\Listeners\TextApplicantOnDecision;

/**
 * Education: schools, colleges, universities, madrasas and coaching
 * centres. Structure, students, guardians, admissions and enrollments; the
 * student in the client's portal; its data in the client's export.
 */
class EducationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([EducationExporter::class], 'module.exporters');
        $this->commands([PruneUnconfirmedApplications::class]);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'education');
        $this->loadViewsFrom($root.'/resources/views', 'education');

        RateLimiter::for('education-import', fn (Request $request) => Limit::perMinute(10)->by('education-import:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('education-preview', fn (Request $request) => Limit::perMinute(60)->by('education-preview:'.($request->user()?->getKey() ?? $request->ip())));
        // The public QR check: per address, so codes cannot be tried one after another.
        RateLimiter::for('education-verify', fn (Request $request) => [Limit::perMinute(20)->by('education-verify:'.$request->ip()), Limit::perDay(300)->by('education-verify-day:'.$request->ip())]);
        // EDU-3a: the application fee's payment page, a few a minute per address.
        RateLimiter::for('education-admission-pay', fn (Request $request) => Limit::perMinute(20)->by('education-admission-pay:'.$request->ip()));

        // An online applicant is told by SMS when the office decides.
        Event::listen(AdmissionDecided::class, TextApplicantOnDecision::class);

        // Online applications never confirmed by SMS code go every night.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('education:prune-applications')->dailyAt('03:50')->withoutOverlapping()->onOneServer();
        });

        // Won admission deals become applications (CRM may be missing: then nothing listens).
        if (class_exists(DealWon::class)) {
            Event::listen(DealWon::class, ApplicationFromCrm::class);
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
