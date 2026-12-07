<?php

namespace Modules\Attendance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Exceptions\AttendanceException;
use Modules\Attendance\Http\AttendancePresenter;
use Modules\Attendance\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Attendance\Http\Requests\TimerReviewRequest;
use Modules\Attendance\Http\Requests\TimerStepRequest;
use Modules\Attendance\Models\Timer;
use Modules\Attendance\Models\TimerMark;
use Modules\Attendance\Services\Locations;
use Modules\Attendance\Services\Punches;
use Modules\Attendance\Services\TimerMode;
use Modules\Attendance\Services\Timers;
use Modules\Attendance\Services\Workplace;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * Timer attendance: a person's own timer (attendance.punch, their own
 * record only), the timers of a unit's people (attendance.view) and
 * settling the ones that need a look (attendance.correct, never one's own).
 */
class TimerController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $workplace,
        private Timers $timers,
        private TimerMode $mode,
        private Punches $punches,
        private Locations $locations,
        private EmployeeDirectory $directory,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AttendancePresenter $presenter,
    ) {}

    /** The running timer, today's timers and the day's target; server_now lets the phone show the right time. */
    public function mine(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $employee = $this->punches->employeeOf($company, $request->user());
        $home = $this->unitOf($employee->unitId);
        $current = $this->timers->current($company, $employee);
        $rules = $this->contexts->forOrganization($home);
        $today = $this->mode->timers($company, $employee->id, $this->workplace->today($company));
        // The outlet each timer was started at, if any.
        $places = $this->workplace->query(TimerMark::class, $company)->whereIn('timer_id', $today->pluck('id')->push($current?->getKey())->filter()->unique()->all())
            ->where('step', 'in')->whereNotNull('place_name')->get()->keyBy('timer_id');
        $own = fn (Timer $timer) => [
            ...$this->presenter->timer($timer),
            'place' => isset($places[$timer->getKey()]) ? ['name' => $places[$timer->getKey()]->place_name, 'distance_m' => $places[$timer->getKey()]->distance_m] : null,
        ];

        return response()->json(['data' => [
            'enabled' => $this->mode->on($home),
            'can_punch' => Gate::allows('attendance.punch', $unit),
            'current' => $current === null ? null : $own($current),
            'today' => $today->map($own)->values(),
            // Stopped by themselves, waiting for someone to say when the work ended.
            'stopped' => $this->timers->waiting($company, $home)->where('employee_id', $employee->id)->where('status', Timer::HELD)
                ->orderByDesc('started_at')->limit(5)->get()->map(fn (Timer $timer) => $this->presenter->timer($timer))->values(),
            'max_minutes' => (int) $this->rules->get('attendance.timer_max_minutes', $rules),
            'full_day_minutes' => (int) $this->rules->get('attendance.timer_full_day_minutes', $rules),
            'location_required' => $this->locations->required($home),
            'location_recorded' => (bool) $this->rules->get('attendance.timer_record_location', $rules),
            'timezone' => $this->workplace->timezone($company),
            'server_now' => now()->toIso8601String(),
        ]]);
    }

    public function step(TimerStepRequest $request, string $organization, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('attendance.punch', $unit);
        $data = $request->validated();
        $timer = $this->timers->mark($company, $request->user(), $step, $data['op_id'], TimerStepRequest::fix($data));

        return response()->json(['data' => $this->presenter->timer($timer), 'meta' => ['server_now' => now()->toIso8601String()]], 201);
    }

    /** Timers of the unit's people between two days, newest first; waiting=1: only those to look at, the days are then optional. */
    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('attendance.view', $unit);
        $data = $request->validate([
            'from' => ['required_unless:waiting,1', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_unless:waiting,1', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['nullable', 'string', 'max:26'],
            'waiting' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $timers = (bool) ($data['waiting'] ?? false)
            ? $this->timers->waiting($company, $unit)
            : $this->workplace->query(Timer::class, $company)->whereIn('unit_id', $this->workplace->subtreeIds($unit));
        $page = $timers
            ->when($data['from'] ?? null, fn ($query, $from) => $query->where('work_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->where('work_date', '<=', $to))
            ->when($data['employee_id'] ?? null, fn ($query, $id) => $query->where('employee_id', $id))
            ->orderByDesc('started_at')->orderByDesc('id')->paginate(PerPage::from($request));
        $list = collect($page->items());
        $employees = $this->directory->many($company, $list->pluck('employee_id')->unique()->values()->all());
        $marks = $this->workplace->query(TimerMark::class, $company)->whereIn('timer_id', $list->pluck('id')->all())->orderBy('marked_at')->orderBy('id')->get()->groupBy('timer_id');
        $visits = $this->timers->visitsIn($company, $list->map(fn (Timer $timer) => $timer->getKey())->all());
        $may = $list->pluck('unit_id')->unique()->mapWithKeys(fn ($id) => [$id => Gate::allows('attendance.correct', $this->unitOf($id))]);

        return response()->json([
            'data' => $list->map(function (Timer $timer) use ($employees, $marks, $may, $visits, $request) {
                $employee = $employees[$timer->employee_id] ?? null;
                $decides = $may[$timer->unit_id] && $employee?->userId !== $request->user()->getKey();

                return [
                    ...$this->presenter->timer($timer, $employee, $marks[$timer->getKey()] ?? collect(), $decides),
                    // Visits made in it (Field force on); null when it is off.
                    'visits' => $visits === null ? null : $visits[$timer->getKey()] ?? ['visits' => 0, 'orders' => 0],
                ];
            })->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function review(TimerReviewRequest $request, string $organization, string $timer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Timer::class, $unit, $company, $timer, AttendanceException::timerNotFound());
        Gate::authorize('attendance.correct', $this->unitOf($found->unit_id));
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->timer($this->timers->review($company, $found, (int) $data['base_version'], $data, $request->user()))]);
    }
}
