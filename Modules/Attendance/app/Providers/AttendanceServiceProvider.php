<?php

namespace Modules\Attendance\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Attendance\Console\AbsenceAlerts;
use Modules\Attendance\Console\CloseDays;
use Modules\Attendance\Console\ForgetLocations;
use Modules\Attendance\Console\StopTimers;
use Modules\Attendance\Console\TimerAlerts;
use Modules\Attendance\Contracts\DeviceAttendance;
use Modules\Attendance\Export\AttendanceExporter;
use Modules\Attendance\Services\DevicePunches;

/**
 * Attendance: shifts, holidays, rosters, punches, days and corrections of a
 * company's employees (HRM's, read through HRM's EmployeeDirectory).
 * Payroll reads Modules\Attendance\Services\AttendanceSummary.
 */
class AttendanceServiceProvider extends ServiceProvider
{
    /** Punches one person may send a minute (a tap or two, retries). */
    private const PUNCHES_PER_MINUTE = 6;

    /** Machine files one person may bring in a minute. */
    private const DEVICE_IMPORTS_PER_MINUTE = 6;

    public function register(): void
    {
        // The client's data export includes attendance (ExportsModuleData).
        $this->app->tag([AttendanceExporter::class], 'module.exporters');
        // Terminal modules (ZKTeco…) bring punches through this contract.
        $this->app->bind(DeviceAttendance::class, DevicePunches::class);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'attendance');

        RateLimiter::for('attendance-punch', fn (Request $request) => Limit::perMinute(self::PUNCHES_PER_MINUTE)
            ->by('attendance-punch:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('attendance-device-import', fn (Request $request) => Limit::perMinute(self::DEVICE_IMPORTS_PER_MINUTE)
            ->by('attendance-device-import:'.($request->user()?->getKey() ?? $request->ip())));

        if ($this->app->runningInConsole()) {
            $this->commands([CloseDays::class, ForgetLocations::class, AbsenceAlerts::class, StopTimers::class, TimerAlerts::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('attendance:stop-timers')->hourly()->withoutOverlapping()->onOneServer();
            // Each company's "yesterday" (its own timezone) is over by then; working a day out twice changes nothing.
            $schedule->command('attendance:close-days')->dailyAt('01:40')->withoutOverlapping()->onOneServer();
            // After close-days, so yesterday's absences are in.
            $schedule->command('attendance:absence-alerts')->dailyAt('01:55')->withoutOverlapping()->onOneServer();
            $schedule->command('attendance:timer-alerts')->dailyAt('02:20')->withoutOverlapping()->onOneServer();
            $schedule->command('attendance:forget-locations')->dailyAt('02:10')->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
