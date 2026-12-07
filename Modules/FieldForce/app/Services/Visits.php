<?php

namespace Modules\FieldForce\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Exceptions\AttendanceException;
use Modules\Attendance\Services\Timers;
use Modules\Attendance\Services\Workplace;
use Modules\Attendance\Support\GeoDistance;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\FieldForce\Exceptions\FieldForceException;
use Modules\FieldForce\Models\Visit;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * Visits (FF-1): "I am here" at an outlet of one's own territories while
 * the attendance timer runs (not on a break), then "done" with what came of
 * it. One visit at a time; a repeated op_id is the same tap. The phone's
 * place is taken only with the first tap and compared with the outlet's
 * saved point: too far away is flagged, or refused where the rule
 * field_force.far_visit_action says so.
 */
class Visits
{
    public function __construct(
        private Workplace $workplace,
        private Timers $timers,
        private EmployeeDirectory $employees,
        private DealerDirectory $dealers,
        private ModuleResolver $modules,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Builder<Visit> */
    public function query(Organization $company): Builder
    {
        return $this->workplace->query(Visit::class, $company);
    }

    public function employeeOf(Organization $company, User $user): EmployeeRecord
    {
        return $this->employees->forUser($company, $user) ?? throw AttendanceException::notLinked();
    }

    /**
     * @param  Organization  $unit  Where the person is working in the app; only outlets they may see there.
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}|null  $fix
     * @param  CarbonImmutable|null  $madeAt  When a phone that was offline recorded it; null = now.
     */
    public function start(Organization $unit, Organization $company, User $user, string $dealerId, string $opId, ?array $fix = null, ?CarbonImmutable $madeAt = null): Visit
    {
        $employee = $this->employeeOf($company, $user);
        if ($kept = $this->started($company, $employee, $opId)) {
            return $kept;
        }
        $home = Organization::query()->findOrFail($employee->unitId);
        if (! $this->modules->isEnabled('field_force', $home)) {
            throw FieldForceException::visitsOff();
        }
        $at = $this->moment($home, $madeAt);
        $dealer = $this->dealers->visible($unit, $company, $user, $dealerId);
        if ($dealer === null || ! in_array($dealer['status'], ['active', 'suspended'], true)) {
            throw FieldForceException::outletNotFound();
        }
        $timer = $this->timers->workingAt($company, $employee, $at) ?? throw FieldForceException::notWorking();
        $place = $this->place($home, $dealer, $fix);

        try {
            return $this->workplace->transaction($company, function () use ($company, $user, $employee, $dealer, $timer, $at, $madeAt, $opId, $place) {
                $own = fn () => $this->query($company)->where('employee_id', $employee->id);
                if ($own()->whereNotNull('open_for')->exists()) {
                    throw FieldForceException::visitOpen();
                }
                if ($own()->where('ended_at', '>', $at)->exists()) {
                    throw FieldForceException::visitOverlap();
                }
                $visit = new Visit;
                $visit->fill([
                    'organization_id' => $company->getKey(), 'unit_id' => $employee->unitId, 'employee_id' => $employee->id, 'user_id' => $user->getKey(),
                    'timer_id' => $timer->getKey(), 'dealer_id' => $dealer['id'], 'territory_id' => $dealer['territory_id'], 'open_for' => $employee->id,
                    'work_date' => $timer->work_date->toDateString(), 'started_at' => $at, 'source' => $madeAt === null ? 'self' : 'offline', 'start_op_id' => $opId, ...$place,
                ])->save();

                return $visit;
            });
        } catch (UniqueConstraintViolationException) {
            // The same tap sent twice at once, or another phone started a visit first.
            return $this->started($company, $employee, $opId) ?? throw FieldForceException::visitOpen();
        }
    }

    /**
     * End one's own visit. Needs no running timer, so nobody is stuck in
     * one; a visit closed after clocking out ended when the timer did.
     *
     * @param  array{outcome: string, note?: string|null}  $data
     */
    public function finish(Organization $company, Visit $visit, string $opId, array $data, ?CarbonImmutable $madeAt = null): Visit
    {
        return $this->workplace->transaction($company, function () use ($company, $visit, $opId, $data, $madeAt) {
            /** @var Visit $visit */
            $visit = $this->query($company)->whereKey($visit->getKey())->lockForUpdate()->firstOrFail();
            if ($visit->finish_op_id === $opId) {
                return $visit;
            }
            if ($visit->ended_at !== null) {
                throw FieldForceException::visitFinished();
            }
            $home = Organization::query()->findOrFail($visit->unit_id);
            $at = $this->moment($home, $madeAt);
            if ($at->lessThan($visit->started_at)) {
                throw FieldForceException::visitOverlap();
            }
            $timerEnd = $this->timers->endOf($company, $visit->timer_id);
            $end = $timerEnd !== null && $timerEnd->lessThan($at) ? $timerEnd->max($visit->started_at) : $at;
            $visit->fill([
                'open_for' => null, 'ended_at' => $end, 'outcome' => $data['outcome'], 'note' => $data['note'] ?? null, 'finish_op_id' => $opId, 'version' => $visit->version + 1,
                // A shut shop needs no minutes.
                'is_short' => $data['outcome'] !== Visit::CLOSED && $visit->started_at->diffInSeconds($end) < (int) $this->rule('field_force.min_visit_minutes', $home) * 60,
            ])->save();

            return $visit;
        });
    }

    public function started(Organization $company, EmployeeRecord $employee, string $opId): ?Visit
    {
        return $this->query($company)->where('employee_id', $employee->id)->where('start_op_id', $opId)->first();
    }

    /** Forget the points of visits older than the rule's days (distances stay). Returns how many. */
    public function forget(Organization $company): int
    {
        return $this->query($company)->whereNotNull('latitude_micro')
            ->where('started_at', '<', now()->subDays((int) $this->rule('field_force.location_retention_days', $company)))
            ->update(['latitude_micro' => null, 'longitude_micro' => null]);
    }

    public function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get($key, $this->contexts->forOrganization($unit));
    }

    /** Whole seconds, as the database keeps them; offline taps no older than Attendance allows. */
    private function moment(Organization $home, ?CarbonImmutable $madeAt): CarbonImmutable
    {
        if ($madeAt !== null) {
            $hours = (int) $this->rule('attendance.offline_max_age_hours', $home);
            if ($madeAt->lessThan(CarbonImmutable::now()->subHours($hours))) {
                throw FieldForceException::offlineTooOld($hours);
            }
            if ($madeAt->greaterThan(CarbonImmutable::now()->addMinutes(5))) {
                throw FieldForceException::offlineFuture();
            }
        }

        return ($madeAt ?? CarbonImmutable::now())->utc()->startOfSecond();
    }

    /**
     * Where the visit began, against the outlet's saved point.
     *
     * @param  array<string, mixed>  $dealer
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}|null  $fix
     * @return array<string, int|string|null>
     */
    private function place(Organization $home, array $dealer, ?array $fix): array
    {
        if ($fix !== null && ! GeoDistance::valid($fix['latitude_micro'], $fix['longitude_micro'])) {
            throw ValidationException::withMessages(['latitude_micro' => __('attendance::attendance.validation.point')]);
        }
        if ($dealer['latitude_micro'] === null || $dealer['longitude_micro'] === null) {
            return ['place_check' => Visit::UNMATCHED, ...($fix ?? [])];
        }
        $block = $this->rule('field_force.far_visit_action', $home) === 'block';
        if ($fix === null) {
            return $block ? throw FieldForceException::locationNeeded() : ['place_check' => Visit::NO_LOCATION];
        }
        $distance = GeoDistance::metres($fix['latitude_micro'], $fix['longitude_micro'], $dealer['latitude_micro'], $dealer['longitude_micro']);
        $max = (int) $this->rule('attendance.geo_max_accuracy_m', $home);
        $check = match (true) {
            $fix['accuracy_m'] > $max => Visit::VAGUE,
            $distance > (int) $this->rule('field_force.visit_radius_m', $home) => Visit::FAR,
            default => Visit::MATCHED,
        };
        if ($block && $check !== Visit::MATCHED) {
            throw $check === Visit::VAGUE ? FieldForceException::locationVague($fix['accuracy_m'], $max) : FieldForceException::tooFar($distance, $dealer['name']);
        }

        return ['place_check' => $check, ...$fix, 'distance_m' => $distance];
    }
}
