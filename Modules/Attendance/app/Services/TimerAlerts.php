<?php

namespace Modules\Attendance\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Notifications\Services\Recipients;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\Attendance\Models\Timer;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * Tells the people who review timers (attendance.correct at the unit) about
 * the ones that stopped by themselves in the last days and still wait: one
 * message per unit, at most once a day. Nobody is told only about their own.
 */
class TimerAlerts
{
    /** Started at most this many days ago; older ones stay in the bell. */
    private const DAYS = 2;

    public function __construct(
        private TenantDatabases $databases,
        private ModuleResolver $modules,
        private Workplace $workplace,
        private EmployeeDirectory $directory,
        private Recipients $recipients,
        private Notifier $notifier,
    ) {}

    /** Returns how many units were told about. */
    public function run(): int
    {
        $sent = 0;
        foreach ([null, ...$this->databases->names()] as $database) {
            $this->databases->onConnection($this->databases->connectionFor($database), function () use (&$sent) {
                $companies = Timer::query()->withoutGlobalScope(OrganizationScope::class)
                    ->where('status', Timer::HELD)->whereNull('reviewed_at')->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    $sent += $this->runFor($company);
                }
            });
        }

        return $sent;
    }

    private function runFor(Organization $company): int
    {
        $today = $this->workplace->today($company);
        $byUnit = $this->workplace->query(Timer::class, $company)->where('status', Timer::HELD)->whereNull('reviewed_at')
            ->where('work_date', '>=', $today->subDays(self::DAYS)->toDateString())->orderBy('started_at')->get()->groupBy('unit_id');

        $sent = 0;
        foreach (Organization::query()->whereKey($byUnit->keys()->all())->get() as $unit) {
            if ($this->modules->isEnabled('attendance', $unit) && Cache::add("attendance:timer-alert:{$unit->getKey()}:{$today->toDateString()}", true, now()->addDays(2))) {
                $this->tell($company, $unit, $byUnit[$unit->getKey()]);
                $sent++;
            }
        }

        return $sent;
    }

    /** @param  Collection<int, Timer>  $timers */
    private function tell(Organization $company, Organization $unit, Collection $timers): void
    {
        $people = $this->directory->many($company, $timers->pluck('employee_id')->unique()->values()->all());
        $zone = $this->workplace->timezone($company);
        $users = array_unique(array_map(fn (Timer $timer) => ($people[$timer->employee_id] ?? null)?->userId, $timers->all()));

        $this->notifier->notify(
            'attendance.timers_waiting',
            $this->recipients->holding('attendance.correct', $unit)->reject(fn (User $user) => $users === [$user->getKey()]),
            fn (string $locale) => [
                'organization' => $unit->displayName($locale),
                'count' => (string) $timers->count(),
                'people' => $timers->map(fn (Timer $timer) => '• '.(($people[$timer->employee_id] ?? null)?->name ?? '').' — '
                    .__('attendance::notifications.started', ['time' => $timer->started_at->setTimezone($zone)->locale($locale)->isoFormat('lll')], $locale))->implode("\n"),
            ],
            $company->partner,
            $company,
        );
    }
}
