<?php

namespace Modules\FieldForce\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Http\Requests\TimerStepRequest;
use Modules\Attendance\Services\Timers;
use Modules\Attendance\Services\Workplace;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\FieldForce\Exceptions\FieldForceException;
use Modules\FieldForce\Http\Requests\VisitFinishRequest;
use Modules\FieldForce\Http\Requests\VisitStartRequest;
use Modules\FieldForce\Http\VisitPresenter;
use Modules\FieldForce\Models\Visit;
use Modules\FieldForce\Services\Visits;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * A person's own visits (field_force.visit) and, for a supervisor
 * (field_force.supervise), the visits of the unit's people in the territories
 * the supervisor looks after.
 */
class VisitController extends Controller
{
    use FindsVisibleOrganizations;

    /** Outlets sent to a phone at once; it puts the nearest first. Beyond that, search. */
    private const OUTLETS = 1000;

    public function __construct(
        private Workplace $workplace,
        private Visits $visits,
        private Timers $timers,
        private DealerDirectory $dealers,
        private EmployeeDirectory $employees,
        private VisitPresenter $presenter,
    ) {}

    /** The running visit and today's visits; whether the timer runs. */
    public function mine(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.visit', $unit);
        $employee = $this->visits->employeeOf($company, $request->user());
        $home = Organization::query()->findOrFail($employee->unitId);
        $own = fn () => $this->visits->query($company)->where('employee_id', $employee->id);
        $current = $own()->whereNotNull('open_for')->first();
        // Past midnight the running timer still belongs to the day it began.
        $day = ($this->timers->current($company, $employee)?->work_date ?? $this->workplace->today($company))->toDateString();

        return response()->json(['data' => [
            'working' => $this->timers->workingAt($company, $employee, CarbonImmutable::now()) !== null,
            'current' => $current === null ? null : $this->presenter->one($company, $current),
            'today' => $this->presenter->list($company, $own()->where('work_date', $day)->orderByDesc('started_at')->get()),
            'radius_m' => (int) $this->visits->rule('field_force.visit_radius_m', $home),
            'location_required' => $this->visits->rule('field_force.far_visit_action', $home) === 'block',
            'timezone' => $this->workplace->timezone($company),
            'server_now' => now()->toIso8601String(),
        ]]);
    }

    /** Outlets the person may visit, with their saved points (the phone's own place is never sent here). */
    public function outlets(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.visit', $unit);
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $outlets = $this->dealers->outlets($unit, $company, $request->user(), $data['search'] ?? null, self::OUTLETS + 1);

        return response()->json(['data' => array_slice($outlets, 0, self::OUTLETS), 'meta' => ['more' => count($outlets) > self::OUTLETS]]);
    }

    public function start(VisitStartRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.visit', $unit);
        $data = $request->validated();
        $visit = $this->visits->start($unit, $company, $request->user(), $data['dealer_id'], $data['op_id'], TimerStepRequest::fix($data));

        return response()->json(['data' => $this->presenter->one($company, $visit)], 201);
    }

    public function finish(VisitFinishRequest $request, string $organization, string $visit): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.visit', $unit);
        $employee = $this->visits->employeeOf($company, $request->user());
        $found = $this->visits->query($company)->where('employee_id', $employee->id)->whereKey($visit)->first() ?? throw FieldForceException::visitNotFound();
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->one($company, $this->visits->finish($company, $found, $data['op_id'], $data))]);
    }

    /** Visits between two days, newest first, with totals; flagged=1: only those whose place did not match or that were very short. */
    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.supervise', $unit);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['nullable', 'string', 'max:26'],
            'territory_id' => ['nullable', 'string', 'max:26'],
            'flagged' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $units = $this->workplace->subtreeIds($unit);
        $territories = $this->dealers->visibleTerritories($unit, $company, $request->user());
        $flagged = fn ($query) => $query->where(fn ($query) => $query->where('place_check', '!=', Visit::MATCHED)->orWhere('is_short', true));
        $visits = fn () => $this->visits->query($company)->whereIn('unit_id', $units)
            ->where('work_date', '>=', $data['from'])->where('work_date', '<=', $data['to'])
            ->when($territories !== null, fn ($query) => $query->whereIn('territory_id', $territories))
            ->when($data['territory_id'] ?? null, fn ($query, $id) => $query->whereIn('territory_id', $this->dealers->territoriesBelow($company, $id)))
            ->when($data['employee_id'] ?? null, fn ($query, $id) => $query->where('employee_id', $id))
            ->when((bool) ($data['flagged'] ?? false), $flagged);
        $page = $visits()->orderByDesc('started_at')->orderByDesc('id')->paginate(PerPage::from($request));
        $list = collect($page->items());

        return response()->json([
            'data' => $this->presenter->list($company, $list, $this->employees->many($company, $list->pluck('employee_id')->unique()->values()->all())),
            'meta' => [
                'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
                'orders' => $visits()->where('outcome', Visit::ORDER)->count(), 'flagged' => $flagged($visits())->count(),
            ],
        ]);
    }

    /** What a supervisor filters by: the territories they look after and the people who made visits there. */
    public function lookups(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->place($organization);
        Gate::authorize('field_force.supervise', $unit);
        $territories = $this->dealers->visibleTerritories($unit, $company, $request->user());
        $people = $this->visits->query($company)->whereIn('unit_id', $this->workplace->subtreeIds($unit))
            ->when($territories !== null, fn ($query) => $query->whereIn('territory_id', $territories))
            ->distinct()->pluck('employee_id')->map(fn ($id) => (string) $id)->all();

        return response()->json(['data' => [
            'territories' => collect($this->dealers->choices($company)['territories'])->filter(fn (array $item) => $territories === null || in_array($item['id'], $territories, true))->values(),
            'employees' => collect($this->employees->many($company, $people))->map(fn ($employee) => ['id' => $employee->id, 'name' => $employee->name])->sortBy('name')->values(),
        ]]);
    }

    /** @return array{0: Organization, 1: Organization} The unit in the address and its company. */
    private function place(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->workplace->companyOf($unit)];
    }
}
