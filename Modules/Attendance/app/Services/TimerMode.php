<?php

namespace Modules\Attendance\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Attendance\Models\Timer;

/** Whether a unit's people use the timer (rule attendance.mode), and the timers of a day. */
class TimerMode
{
    /** @var array<string, bool> */
    private array $past = [];

    public function __construct(
        private Workplace $workplace,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function on(Organization $unit): bool
    {
        return $this->rules->get('attendance.mode', $this->contexts->forOrganization($unit)) === 'timer';
    }

    /** As it was on that day too, so turning the timer on never makes earlier days absent. */
    public function onDay(Organization $company, Organization $unit, CarbonImmutable $day, CarbonImmutable $now): bool
    {
        if (! $this->on($unit)) {
            return false;
        }
        $end = $this->workplace->at($company, $day->addDay(), 0)->subSecond();

        return $end->greaterThanOrEqualTo($now)
            || ($this->past[$unit->getKey().$day->toDateString()] ??= $this->rules->get('attendance.mode', $this->contexts->forOrganization($unit), $end) === 'timer');
    }

    /** @return Collection<int, Timer> The day's timers, oldest first, without rejected ones. */
    public function timers(Organization $company, string $employeeId, CarbonImmutable $day): Collection
    {
        return $this->workplace->query(Timer::class, $company)->where('employee_id', $employeeId)
            ->where('work_date', $day->toDateString())->where('status', '!=', Timer::REJECTED)->orderBy('started_at')->get();
    }
}
