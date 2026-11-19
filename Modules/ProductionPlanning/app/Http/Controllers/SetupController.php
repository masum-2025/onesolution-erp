<?php

namespace Modules\ProductionPlanning\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\PlanningFeed;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Http\Controllers\Concerns\FindsPlanning;
use Modules\ProductionPlanning\Http\PlanningPresenter;
use Modules\ProductionPlanning\Http\Requests\CalendarDayRequest;
use Modules\ProductionPlanning\Http\Requests\CapacityRequest;
use Modules\ProductionPlanning\Http\Requests\CurveRequest;
use Modules\ProductionPlanning\Models\CalendarDay;
use Modules\ProductionPlanning\Models\Capacity;
use Modules\ProductionPlanning\Models\LearningCurve;
use Modules\ProductionPlanning\Services\Capacities;
use Modules\ProductionPlanning\Services\Curves;
use Modules\ProductionPlanning\Services\Materials;
use Modules\ProductionPlanning\Services\Planner;

/**
 * Planning setup, for the unit and below: lines with their capacity rows,
 * calendar days, learning curves and ready-made curves (read:
 * production_planning.view; changed: production_planning.manage at the
 * line's or day's unit, curves at the company), and what the forms need.
 */
class SetupController extends Controller
{
    use FindsPlanning;

    public function __construct(
        private Planner $planner,
        private Capacities $capacities,
        private Curves $curves,
        private PlanningFeed $feed,
        private Materials $materials,
        private PlanningPresenter $presenter,
    ) {}

    /** Active lines, curves in use, today, the unit's planning rules and whether Procurement is on. */
    public function lookups(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);

        return response()->json(['data' => [
            'lines' => $this->feed->lines($company, $this->unitIds($unit), null, true),
            'curves' => $this->curves->list($company, true)->map(fn (LearningCurve $curve) => $this->presenter->curve($curve))->values(),
            'today' => $this->planner->today($company)->toDateString(),
            'procurement' => $this->materials->procurementOn($company),
            'rules' => [
                'week_off_days' => array_map('intval', (array) $this->planner->rule('week_off_days', $unit)),
                'ship_buffer_days' => (int) $this->planner->rule('ship_buffer_days', $unit),
                'material_lead_days' => (int) $this->planner->rule('material_lead_days', $unit),
                'horizon_days' => (int) $this->planner->rule('horizon_days', $unit),
                'shift_minutes' => (int) $this->planner->factoryRule('shift_minutes', $unit),
                'target_efficiency_bp' => (int) $this->planner->factoryRule('target_efficiency_bp', $unit),
            ],
        ]]);
    }

    /** Every line (on or off) with its capacity rows, and every curve. */
    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $lines = $this->feed->lines($company, $this->unitIds($unit));
        $rows = $this->capacities->rows($company, array_column($lines, 'id'))->groupBy('line_id');

        return response()->json(['data' => [
            'lines' => array_map(fn (array $line) => [...$line, 'capacities' => ($rows[$line['id']] ?? collect())->map(fn (Capacity $row) => $this->presenter->capacity($row))->values()], $lines),
            'curves' => $this->curves->list($company)->map(fn (LearningCurve $curve) => $this->presenter->curve($curve))->values(),
        ]]);
    }

    public function presets(string $organization): JsonResponse
    {
        [$unit] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);

        return response()->json(['data' => $this->curves->presets()]);
    }

    public function applyPreset(Request $request, string $organization, string $key): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.manage', $company);

        return response()->json(['data' => $this->curves->apply($company, $key, $request->user())]);
    }

    public function storeCurve(CurveRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.manage', $company);

        return response()->json(['data' => $this->presenter->curve($this->curves->save($company, null, $request->validated(), $request->user()))], 201);
    }

    public function updateCurve(CurveRequest $request, string $organization, string $curve): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.manage', $company);
        $found = $this->planner->query(LearningCurve::class, $company)->whereKey($curve)->first() ?? throw PlanningException::notFound('curve');

        return response()->json(['data' => $this->presenter->curve($this->curves->save($company, $found, $request->validated(), $request->user()))]);
    }

    public function storeCapacity(CapacityRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $line = $this->lineIn($unit, $company, $request->validated('line_id'));
        Gate::authorize('production_planning.manage', $this->unitOf($line['unit_id']));

        return response()->json(['data' => $this->presenter->capacity($this->capacities->saveCapacity($company, $line, null, $request->validated(), $request->user()))], 201);
    }

    public function updateCapacity(CapacityRequest $request, string $organization, string $capacity): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $row = $this->recordIn(Capacity::class, $unit, $company, $capacity, 'capacity');
        Gate::authorize('production_planning.manage', $this->unitOf($row->unit_id));
        $line = $this->capacities->line($company, $row->line_id);

        return response()->json(['data' => $this->presenter->capacity($this->capacities->saveCapacity($company, $line, $row, $request->validated(), $request->user()))]);
    }

    public function destroyCapacity(CapacityRequest $request, string $organization, string $capacity): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $row = $this->recordIn(Capacity::class, $unit, $company, $capacity, 'capacity');
        Gate::authorize('production_planning.manage', $this->unitOf($row->unit_id));
        $this->capacities->removeCapacity($company, $row, (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /** Calendar days of the unit and below between two days (default: this month and the next two). */
    public function calendar(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $query = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = isset($query['from']) ? CarbonImmutable::parse($query['from'], 'UTC') : $this->planner->today($company)->startOfMonth();
        $to = isset($query['to']) ? CarbonImmutable::parse($query['to'], 'UTC') : $from->addMonths(3)->subDay();
        if ($to->gt($from->addDays(400))) {
            $to = $from->addDays(400);
        }

        return response()->json(['data' => $this->capacities->calendar($company, $this->unitIds($unit), $from, $to)->map(fn (CalendarDay $day) => $this->presenter->day($day))->values()]);
    }

    public function storeDay(CalendarDayRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $line = $request->validated('line_id') !== null ? $this->lineIn($unit, $company, $request->validated('line_id')) : null;
        $at = $line !== null ? $this->unitOf($line['unit_id']) : $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('production_planning.manage', $at);

        return response()->json(['data' => $this->presenter->day($this->capacities->saveDay($company, $at, $line, null, $request->validated(), $request->user()))], 201);
    }

    public function updateDay(CalendarDayRequest $request, string $organization, string $day): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(CalendarDay::class, $unit, $company, $day, 'calendar_day');
        Gate::authorize('production_planning.manage', $this->unitOf($found->unit_id));

        return response()->json(['data' => $this->presenter->day($this->capacities->saveDay($company, $this->unitOf($found->unit_id), null, $found, $request->validated(), $request->user()))]);
    }

    public function destroyDay(CalendarDayRequest $request, string $organization, string $day): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(CalendarDay::class, $unit, $company, $day, 'calendar_day');
        Gate::authorize('production_planning.manage', $this->unitOf($found->unit_id));
        $this->capacities->removeDay($company, $found, (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }
}
