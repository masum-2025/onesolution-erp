<?php

namespace Modules\Attendance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Http\AttendancePresenter;
use Modules\Attendance\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Attendance\Http\Requests\CorrectionRequest;
use Modules\Attendance\Models\Correction;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Services\Corrections;
use Modules\Attendance\Services\Days;
use Modules\Attendance\Services\Locations;
use Modules\Attendance\Services\Punches;
use Modules\Attendance\Services\Workplace;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * An employee's own attendance, through the login HR linked to them: today,
 * checking in and out (attendance.punch), their days of a month and asking
 * to fix one. Only their own records, ever. Checking in needs
 * attendance.punch where they signed in (their own record: their unit in
 * HRM may sit below the membership that holds the permission).
 */
class MeController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $workplace,
        private Punches $punches,
        private Days $days,
        private Corrections $corrections,
        private Locations $locations,
        private AttendancePresenter $presenter,
    ) {}

    /** Who they are here, today's day and punches, and whether they may punch. */
    public function show(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());
        // The work day a punch now would go to: last night's shift until its window closes.
        $today = $this->days->workDayAt($company, $employee, CarbonImmutable::now());
        $day = $this->days->compute($company, $employee, $today);

        return response()->json(['data' => [
            'employee' => $this->presenter->employee($employee),
            'today' => $day === null ? null : $this->presenter->day($day),
            'punches' => $this->workplace->query(Punch::class, $company)->where('employee_id', $employee->id)->whereNull('voided_at')
                ->where('punched_at', '>=', $this->workplace->at($company, $today->subDay(), 0))
                ->orderByDesc('punched_at')->limit(20)->get()->map(fn (Punch $punch) => $this->presenter->punch($punch))->values(),
            'timezone' => $this->workplace->timezone($company),
            'can_punch' => Gate::allows('attendance.punch', $unit),
            // The button: in, break_start, break_end or out; when the check-out opens; since when on a break.
            'tap' => $this->tap($company, $employee),
            // The phone sends where it is only when the person's unit asks for it.
            'location_required' => $this->locations->required($this->unitOf($employee->unitId)),
        ]]);
    }

    public function punch(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());
        Gate::authorize('attendance.punch', $unit);
        $data = $request->validate([
            'op_id' => ['nullable', 'string', 'max:64'],
            'latitude_micro' => ['nullable', 'integer', 'required_with:longitude_micro,accuracy_m'],
            'longitude_micro' => ['nullable', 'integer', 'required_with:latitude_micro'],
            'accuracy_m' => ['nullable', 'integer', 'min:0', 'required_with:latitude_micro'],
            // The step the screen showed (ATT-BRK); left out, a plain tap as before.
            'kind' => ['nullable', 'string', 'in:'.implode(',', Punch::KINDS)],
            // Checking out before it opens, said on purpose ("Leaving early").
            'early' => ['nullable', 'boolean'],
        ]);
        $fix = isset($data['latitude_micro']) ? ['latitude_micro' => (int) $data['latitude_micro'], 'longitude_micro' => (int) $data['longitude_micro'], 'accuracy_m' => (int) $data['accuracy_m']] : null;

        $punch = $this->punches->self($company, $request->user(), $data['op_id'] ?? null, $fix, $data['kind'] ?? null, (bool) ($data['early'] ?? false));
        $day = $this->days->compute($company, $employee, $this->days->workDayAt($company, $employee, $punch->punched_at));

        return response()->json(['data' => [
            'punch' => $this->presenter->punch($punch),
            'day' => $day === null ? null : $this->presenter->day($day),
            // A second tap within a minute (or the same op_id again) is the punch already made, not a new one.
            'repeated' => ! $punch->wasRecentlyCreated,
            'tap' => $this->tap($company, $employee),
        ]], 201);
    }

    /** @return array<string, mixed> */
    private function tap(Organization $company, EmployeeRecord $employee): array
    {
        $tap = $this->days->selfTap($company, $employee, CarbonImmutable::now());

        return [
            ...$tap,
            'checkout_from' => $tap['checkout_from']?->toIso8601String(),
            'on_break_since' => $tap['on_break_since']?->toIso8601String(),
        ];
    }

    /** Their days of a month (default: this month, up to today). */
    public function days(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;
        $today = $this->workplace->today($company);
        $from = $month === null ? $today->startOfMonth() : CarbonImmutable::parse("{$month}-01", 'UTC');
        $to = $from->endOfMonth()->startOfDay()->min($today);

        $days = $to->lessThan($from) ? collect() : $this->days->computeRange($company, [$employee], $from, $to);

        return response()->json(['data' => $days->sortByDesc(fn ($day) => $day->work_date)->map(fn ($day) => $this->presenter->day($day))->values()]);
    }

    public function corrections(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());

        return response()->json(['data' => $this->workplace->query(Correction::class, $company)->where('employee_id', $employee->id)
            ->orderByDesc('work_date')->limit(50)->get()->map(fn (Correction $correction) => $this->presenter->correction($correction))->values()]);
    }

    public function ask(CorrectionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());
        Gate::authorize('attendance.punch', $unit);

        $correction = $this->corrections->ask($company, $employee, $request->safe()->except('employee_id'), $request->user());

        return response()->json(['data' => $this->presenter->correction($correction)], 201);
    }
}
