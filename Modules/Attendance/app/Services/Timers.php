<?php

namespace Modules\Attendance\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Contracts\FieldWork;
use Modules\Attendance\Exceptions\AttendanceException;
use Modules\Attendance\Models\Timer;
use Modules\Attendance\Models\TimerMark;
use Modules\Attendance\Support\GeoDistance;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * Timer attendance (ATT-4): clock in, break, resume, clock out, as often a
 * day as needed, one timer at a time. Each tap is kept as it happened and
 * the timer is worked out from its taps, so a closed app or a dead phone
 * loses nothing; a repeated op_id is the same tap.
 *
 * A timer nobody stopped ends by itself after attendance.timer_max_minutes
 * and is held: its time counts only once someone else (attendance.correct)
 * says when the work ended. Taps made offline that arrive later still find
 * their held timer. Breaks beyond attendance.timer_break_max_minutes are
 * flagged but the time worked counts.
 */
class Timers
{
    public function __construct(
        private Workplace $workplace,
        private TimerMode $mode,
        private Days $days,
        private Locations $locations,
        private EmployeeDirectory $directory,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /** The person's running timer, if any (one running too long is stopped first). */
    public function current(Organization $company, EmployeeRecord $employee): ?Timer
    {
        $timer = $this->workplace->query(Timer::class, $company)->where('open_for', $employee->id)->first();
        $timer = $timer === null ? null : $this->settle($company, $timer);

        return $timer?->open() ? $timer : null;
    }

    /** The timer the person was working in at a moment (not on a break), for field work; null when they were not. */
    public function workingAt(Organization $company, EmployeeRecord $employee, CarbonImmutable $at): ?Timer
    {
        $this->current($company, $employee);
        $timer = $this->workplace->query(Timer::class, $company)->where('employee_id', $employee->id)->where('status', '!=', Timer::REJECTED)
            ->where('started_at', '<=', $at)->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $at))->orderByDesc('started_at')->first();
        if ($timer === null) {
            return null;
        }
        $last = $this->workplace->query(TimerMark::class, $company)->where('timer_id', $timer->getKey())->where('marked_at', '<=', $at)->orderByDesc('marked_at')->orderByDesc('id')->first();

        return $last?->step === 'break' ? null : $timer;
    }

    /** When a timer ended; null while it runs. */
    public function endOf(Organization $company, string $timerId): ?CarbonImmutable
    {
        return $this->workplace->query(Timer::class, $company)->whereKey($timerId)->first()?->ended_at;
    }

    /**
     * Visits made in these timers (Field force); null when no module keeps them.
     *
     * @param  list<string>  $timerIds
     * @return array<string, array{visits: int, orders: int}>|null
     */
    public function visitsIn(Organization $company, array $timerIds): ?array
    {
        foreach (app()->tagged('attendance.field_work') as $work) {
            if ($work instanceof FieldWork && ($visits = $work->visitsIn($company, $timerIds)) !== null) {
                return $visits;
            }
        }

        return null;
    }

    /**
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}|null  $fix
     * @param  CarbonImmutable|null  $madeAt  When a phone that was offline recorded it; null = now.
     */
    public function mark(Organization $company, User $user, string $step, string $opId, ?array $fix = null, ?CarbonImmutable $madeAt = null): Timer
    {
        $employee = $this->directory->forUser($company, $user) ?? throw AttendanceException::notLinked();
        if ($kept = $this->kept($company, $employee, $opId)) {
            return $kept;
        }
        $unit = Organization::query()->findOrFail($employee->unitId);
        // Whole seconds, as the database keeps them.
        $at = ($madeAt ?? CarbonImmutable::now())->utc()->startOfSecond();
        if ($madeAt !== null) {
            $this->assertRecent($unit, $madeAt);
        }
        // Only starting needs the timer on: turning it off never traps someone in a running one.
        if ($step === 'in') {
            $this->assertMayStart($company, $unit, $employee, $at);
        }
        $where = $this->where($company, $unit, $user, $step, $fix);
        $this->current($company, $employee);

        try {
            return $this->workplace->transaction($company, function () use ($company, $employee, $user, $step, $opId, $at, $madeAt, $where) {
                $timer = $step === 'in' ? $this->start($company, $employee, $at) : $this->timerFor($company, $employee, $step, $at, $madeAt !== null);
                (new TimerMark)->fill([
                    'organization_id' => $company->getKey(), 'employee_id' => $employee->id, 'timer_id' => $timer->getKey(), 'step' => $step,
                    'marked_at' => $at, 'source' => $madeAt === null ? 'self' : 'offline', 'op_id' => $opId, 'created_by' => $user->getKey(), ...$where,
                ])->save();
                $this->workOut($company, $timer);
                $this->days->compute($company, $employee, $timer->work_date);

                return $timer;
            });
        } catch (UniqueConstraintViolationException) {
            // The same tap sent twice at once, or another phone clocked in first.
            return $this->kept($company, $employee, $opId) ?? throw AttendanceException::timerRunning();
        }
    }

    /**
     * Someone else settles a stopped timer: approve it (with the time the
     * work really ended and the break, when they differ) or reject it.
     *
     * @param  array{action: string, reason: string, ended_at?: string|null, break_minutes?: int|null}  $data  ended_at is local ("2026-12-07T18:00").
     */
    public function review(Organization $company, Timer $timer, int $baseVersion, array $data, User $actor): Timer
    {
        return $this->workplace->transaction($company, function () use ($company, $timer, $baseVersion, $data, $actor) {
            /** @var Timer $timer */
            $timer = $this->workplace->query(Timer::class, $company)->whereKey($timer->getKey())->lockForUpdate()->firstOrFail();
            if ($timer->version !== $baseVersion) {
                throw AttendanceException::versionConflict(['version' => $timer->version, 'status' => $timer->status]);
            }
            $employee = $this->directory->find($company, $timer->employee_id) ?? throw AttendanceException::employeeNotFound();
            if ($employee->userId === $actor->getKey()) {
                throw AttendanceException::ownTimer();
            }
            if ($timer->open()) {
                throw AttendanceException::timerStillRunning();
            }
            if ($timer->status === Timer::REJECTED) {
                throw AttendanceException::timerRejected();
            }
            $back = (int) $this->rule('attendance.correction_max_days', Organization::query()->findOrFail($employee->unitId));
            if ($timer->work_date->toDateString() < $this->workplace->today($company)->subDays($back)->toDateString()) {
                throw ValidationException::withMessages(['ended_at' => __('attendance::attendance.validation.correction_window', ['days' => $back])]);
            }

            $old = $this->values($timer);
            if ($data['action'] === 'reject') {
                $timer->fill(['status' => Timer::REJECTED, 'worked_minutes' => 0]);
            } else {
                $this->applyTimes($company, $timer, $data);
            }
            $timer->fill(['reviewed_by' => $actor->getKey(), 'reviewed_at' => now(), 'review_note' => $data['reason'], 'version' => $timer->version + 1])->save();
            $this->audit->record('attendance.timer_reviewed', $timer, old: $old, new: $this->values($timer), reason: $data['reason'], actor: $actor, organizationId: $company->getKey());
            $this->days->compute($company, $employee, $timer->work_date);

            return $timer;
        });
    }

    /** Stop the company's timers that ran too long. Returns how many. */
    public function stopOverdue(Organization $company): int
    {
        return $this->workplace->query(Timer::class, $company)->whereNotNull('open_for')->get()
            ->filter(fn (Timer $timer) => ! $this->settle($company, $timer)->open())->count();
    }

    /**
     * Timers of the unit and below to look at, as far back as they can still be reviewed.
     *
     * @return Builder<Timer>
     */
    public function waiting(Organization $company, Organization $unit): Builder
    {
        $back = (int) $this->rule('attendance.correction_max_days', $unit);

        return $this->workplace->query(Timer::class, $company)->whereIn('unit_id', $this->workplace->subtreeIds($unit))
            ->whereNotNull('flag')->whereNull('reviewed_at')->where('work_date', '>=', $this->workplace->today($company)->subDays($back)->toDateString());
    }

    private function kept(Organization $company, EmployeeRecord $employee, string $opId): ?Timer
    {
        $mark = $this->workplace->query(TimerMark::class, $company)->where('employee_id', $employee->id)->where('op_id', $opId)->first();

        return $mark === null ? null : $this->workplace->query(Timer::class, $company)->findOrFail($mark->timer_id);
    }

    private function assertRecent(Organization $unit, CarbonImmutable $madeAt): void
    {
        $hours = (int) $this->rule('attendance.offline_max_age_hours', $unit);
        if ($madeAt->lessThan(CarbonImmutable::now()->subHours($hours))) {
            throw AttendanceException::offlineTooOld($hours);
        }
        if ($madeAt->greaterThan(CarbonImmutable::now()->addMinutes(5))) {
            throw AttendanceException::offlineFuture();
        }
    }

    private function assertMayStart(Organization $company, Organization $unit, EmployeeRecord $employee, CarbonImmutable $at): void
    {
        if (! (bool) $this->rule('attendance.self_punch', $unit)) {
            throw AttendanceException::selfPunchOff();
        }
        if (! $this->mode->on($unit)) {
            throw AttendanceException::timerOff();
        }
        if (! $employee->employedOn($this->workplace->dayOf($company, $at))) {
            throw AttendanceException::notEmployed();
        }
    }

    /**
     * Clocking in and out happens at a workplace where the unit asks for it
     * (attendance.geo_fence_required), or at an outlet of one's own where
     * Field force allows it; elsewhere the place is only noted, when
     * attendance.timer_record_location says so. Breaks: never.
     *
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}|null  $fix
     * @return array<string, int|string>
     */
    private function where(Organization $company, Organization $unit, User $user, string $step, ?array $fix): array
    {
        if (! in_array($step, ['in', 'out'], true)) {
            return [];
        }
        if ($this->locations->required($unit)) {
            try {
                return $this->locations->check($company, $unit, $fix);
            } catch (AttendanceException $exception) {
                // Only for a good fix away from every workplace.
                $place = in_array($exception->errorCode(), ['outside_workplace', 'no_workplaces'], true) ? $this->fieldPlace($company, $unit, $user, $fix) : [];

                return $place === [] ? throw $exception : [...$fix, ...$place];
            }
        }
        if ($fix === null || ! (bool) $this->rule('attendance.timer_record_location', $unit)) {
            return [];
        }
        if (! GeoDistance::valid($fix['latitude_micro'], $fix['longitude_micro'])) {
            throw ValidationException::withMessages(['latitude_micro' => __('attendance::attendance.validation.point')]);
        }

        $vague = $fix['accuracy_m'] > (int) $this->rule('attendance.geo_max_accuracy_m', $unit);

        return [...$fix, ...($vague ? [] : $this->fieldPlace($company, $unit, $user, $fix))];
    }

    /**
     * The outlet or dealer point the person is at (Field force), as the fields a tap keeps; nothing when there is none.
     *
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}  $fix
     * @return array{}|array{place_id: string, place_name: string, distance_m: int}
     */
    private function fieldPlace(Organization $company, Organization $unit, User $user, array $fix): array
    {
        foreach (app()->tagged('attendance.field_work') as $work) {
            if ($work instanceof FieldWork && ($place = $work->placeAt($company, $unit, $user, $fix)) !== null) {
                return ['place_id' => $place['id'], 'place_name' => $place['name'], 'distance_m' => $place['distance_m']];
            }
        }

        return [];
    }

    private function start(Organization $company, EmployeeRecord $employee, CarbonImmutable $at): Timer
    {
        $timers = fn () => $this->workplace->query(Timer::class, $company)->where('employee_id', $employee->id);
        if ($timers()->whereNotNull('open_for')->exists()) {
            throw AttendanceException::timerRunning();
        }
        if ($timers()->where('status', '!=', Timer::REJECTED)->where('ended_at', '>', $at)->exists()) {
            throw AttendanceException::timerOverlap();
        }
        $timer = new Timer;
        $timer->fill([
            'organization_id' => $company->getKey(), 'unit_id' => $employee->unitId, 'employee_id' => $employee->id, 'open_for' => $employee->id,
            'work_date' => $this->workplace->dayOf($company, $at)->toDateString(), 'status' => Timer::RUNNING, 'started_at' => $at,
            'break_seconds' => 0, 'worked_minutes' => 0, 'version' => 0,
        ])->save();

        return $timer;
    }

    /** The timer a break, resume or out belongs to: the running one, or (made offline) a held one it falls inside. */
    private function timerFor(Organization $company, EmployeeRecord $employee, string $step, CarbonImmutable $at, bool $offline): Timer
    {
        $timers = fn () => $this->workplace->query(Timer::class, $company)->where('employee_id', $employee->id)->lockForUpdate();
        $held = fn () => $timers()->where('status', Timer::HELD)->whereNull('reviewed_at')->orderByDesc('started_at');
        $timer = $timers()->where('open_for', $employee->id)->where('started_at', '<=', $at)->first()
            ?? ($offline ? $held()->where('started_at', '<=', $at)->where('ended_at', '>=', $at)->first() : null);
        if ($timer === null) {
            throw $held()->first() !== null ? AttendanceException::timerStopped() : AttendanceException::timerNotRunning();
        }

        $last = $this->workplace->query(TimerMark::class, $company)->where('timer_id', $timer->getKey())->orderByDesc('marked_at')->orderByDesc('id')->first();
        if ($last !== null && ($last->marked_at->greaterThan($at) || $last->step === 'out')) {
            throw AttendanceException::timerOverlap();
        }
        $onBreak = $last?->step === 'break';
        if ($step === 'break' && $onBreak) {
            throw AttendanceException::alreadyOnBreak();
        }
        if ($step === 'resume' && ! $onBreak) {
            throw AttendanceException::notOnBreak();
        }

        return $timer;
    }

    /** Stop a timer that ran past the rule's minutes. */
    private function settle(Organization $company, Timer $timer): Timer
    {
        if (CarbonImmutable::now()->lessThan($this->limit($timer))) {
            return $timer;
        }

        return $this->workplace->transaction($company, function () use ($company, $timer) {
            /** @var Timer $timer */
            $timer = $this->workplace->query(Timer::class, $company)->whereKey($timer->getKey())->lockForUpdate()->firstOrFail();
            if ($timer->open()) {
                $this->workOut($company, $timer);
                if ($employee = $this->directory->find($company, $timer->employee_id)) {
                    $this->days->compute($company, $employee, $timer->work_date);
                }
            }

            return $timer;
        });
    }

    /** Work the timer out again from its taps. */
    private function workOut(Organization $company, Timer $timer): void
    {
        $break = 0;
        $breakFrom = null;
        $end = null;
        foreach ($this->workplace->query(TimerMark::class, $company)->where('timer_id', $timer->getKey())->orderBy('marked_at')->orderBy('id')->get() as $mark) {
            if ($breakFrom !== null && in_array($mark->step, ['resume', 'out'], true)) {
                $break += (int) $breakFrom->diffInSeconds($mark->marked_at);
                $breakFrom = null;
            }
            if ($mark->step === 'break') {
                $breakFrom = $mark->marked_at;
            }
            if ($mark->step === 'out') {
                $end = $mark->marked_at;
            }
        }

        $limit = $this->limit($timer);
        $held = $end === null ? CarbonImmutable::now()->greaterThanOrEqualTo($limit) : $end->greaterThan($limit);
        $ended = $held ? $limit : $end;
        $status = match (true) {
            $held => Timer::HELD,
            $end !== null => Timer::DONE,
            default => $breakFrom === null ? Timer::RUNNING : Timer::ON_BREAK,
        };
        $maxBreak = (int) $this->rule('attendance.timer_break_max_minutes', Organization::query()->findOrFail($timer->unit_id));
        $timer->fill([
            'status' => $status, 'ended_at' => $ended, 'break_started_at' => $status === Timer::ON_BREAK ? $breakFrom : null, 'break_seconds' => $break,
            'open_for' => $ended === null ? $timer->employee_id : null,
            'flag' => match (true) {
                $held => Timer::AUTO_STOPPED,
                $end !== null && $break > $maxBreak * 60 => Timer::LONG_BREAK,
                default => null,
            },
            'worked_minutes' => $status === Timer::DONE ? $this->worked($timer->started_at, $end, $break) : 0,
            'version' => $timer->version + 1,
        ])->save();
    }

    /** @param  array{ended_at?: string|null, break_minutes?: int|null}  $data */
    private function applyTimes(Organization $company, Timer $timer, array $data): void
    {
        if ($timer->status === Timer::HELD && empty($data['ended_at'])) {
            throw ValidationException::withMessages(['ended_at' => __('attendance::attendance.validation.timer_end_needed')]);
        }
        $end = empty($data['ended_at']) ? $timer->ended_at : $this->workplace->localInstant($company, $data['ended_at']);
        $break = isset($data['break_minutes']) ? (int) $data['break_minutes'] * 60 : $timer->break_seconds;
        if (! $end->greaterThan($timer->started_at) || $end->greaterThan(CarbonImmutable::now()) || $end->greaterThan($timer->started_at->addDay())) {
            throw ValidationException::withMessages(['ended_at' => __('attendance::attendance.validation.timer_end')]);
        }
        if ($break > (int) $timer->started_at->diffInSeconds($end)) {
            throw ValidationException::withMessages(['break_minutes' => __('attendance::attendance.validation.timer_break')]);
        }
        $next = $this->workplace->query(Timer::class, $company)->where('employee_id', $timer->employee_id)->whereKeyNot($timer->getKey())
            ->where('status', '!=', Timer::REJECTED)->where('started_at', '>=', $timer->started_at)->where('started_at', '<', $end)->exists();
        if ($next) {
            throw AttendanceException::timerOverlap();
        }
        $timer->fill(['status' => Timer::DONE, 'ended_at' => $end, 'break_seconds' => $break, 'worked_minutes' => $this->worked($timer->started_at, $end, $break)]);
    }

    private function worked(CarbonImmutable $start, CarbonImmutable $end, int $break): int
    {
        return intdiv(max(0, (int) $start->diffInSeconds($end) - $break), 60);
    }

    private function limit(Timer $timer): CarbonImmutable
    {
        return $timer->started_at->addMinutes((int) $this->rule('attendance.timer_max_minutes', Organization::query()->findOrFail($timer->unit_id)));
    }

    private function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get($key, $this->contexts->forOrganization($unit));
    }

    /** @return array<string, mixed> */
    private function values(Timer $timer): array
    {
        return [
            'employee_id' => $timer->employee_id, 'work_date' => $timer->work_date->toDateString(), 'status' => $timer->status, 'flag' => $timer->flag,
            'started_at' => $timer->started_at->toIso8601String(), 'ended_at' => $timer->ended_at?->toIso8601String(),
            'break_minutes' => intdiv($timer->break_seconds, 60), 'worked_minutes' => $timer->worked_minutes,
        ];
    }
}
