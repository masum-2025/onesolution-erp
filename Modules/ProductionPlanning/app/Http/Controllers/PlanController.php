<?php

namespace Modules\ProductionPlanning\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Http\Controllers\Concerns\FindsPlanning;
use Modules\ProductionPlanning\Http\PlanningPresenter;
use Modules\ProductionPlanning\Http\Requests\PlanRequest;
use Modules\ProductionPlanning\Models\Plan;
use Modules\ProductionPlanning\Services\Board;
use Modules\ProductionPlanning\Services\Materials;
use Modules\ProductionPlanning\Services\Plans;

/**
 * Plans in the unit and below (read: production_planning.view; written,
 * moved and stepped: production_planning.plan at the line's unit, and at
 * the new line's unit when moved); a plan against actual output; a
 * requisition for a planned order's material shortage.
 */
class PlanController extends Controller
{
    use FindsPlanning;

    private const STEPS = ['firm', 'unfirm', 'done', 'cancel', 'split'];

    public function __construct(private Plans $plans, private Board $board, private Materials $materials, private PlanningPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Plan::STATUSES)], 'line_id' => ['nullable', 'string', 'size:26'],
            'order_id' => ['nullable', 'string', 'size:26'],
        ]);

        return response()->json(['data' => $this->presenter->plans($company, $this->plans->list($company, $this->unitIds($unit), $filters))]);
    }

    public function show(string $organization, string $plan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $found = $this->recordIn(Plan::class, $unit, $company, $plan, 'plan');

        return response()->json(['data' => $this->presenter->plans($company, collect([$found]), $this->plans->days($company, [$found->getKey()]))[0]]);
    }

    public function store(PlanRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $line = $this->lineIn($unit, $company, $request->validated('line_id'));
        Gate::authorize('production_planning.plan', $this->unitOf($line['unit_id']));
        $plan = $this->plans->create($company, $line, $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($company, $plan)], 201);
    }

    public function update(PlanRequest $request, string $organization, string $plan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Plan::class, $unit, $company, $plan, 'plan');
        Gate::authorize('production_planning.plan', $this->unitOf($found->unit_id));
        $toLine = null;
        if ($request->validated('line_id') !== null && $request->validated('line_id') !== $found->line_id) {
            $toLine = $this->lineIn($unit, $company, $request->validated('line_id'));
            Gate::authorize('production_planning.plan', $this->unitOf($toLine['unit_id']));
        }
        $saved = $this->plans->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $toLine, $request->user());

        return response()->json(['data' => $this->shaped($company, $saved)]);
    }

    public function step(PlanRequest $request, string $organization, string $plan, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Plan::class, $unit, $company, $plan, 'plan');
        if (! in_array($step, self::STEPS, true)) {
            throw PlanningException::unknownStep();
        }
        Gate::authorize('production_planning.plan', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        $actor = $request->user();
        $toLine = null;
        if ($step === 'split' && $request->validated('line_id') !== null && $request->validated('line_id') !== $found->line_id) {
            $toLine = $this->lineIn($unit, $company, $request->validated('line_id'));
            Gate::authorize('production_planning.plan', $this->unitOf($toLine['unit_id']));
        }

        $changed = match ($step) {
            'firm' => $this->plans->firm($company, $found, $version, $actor),
            'unfirm' => $this->plans->unfirm($company, $found, $version, $actor),
            'done' => $this->plans->done($company, $found, $version, $actor),
            'cancel' => $this->plans->cancel($company, $found, $version, (string) $request->validated('reason'), $actor),
            'split' => $this->plans->split($company, $found, $version, $request->validated(), $toLine, $actor),
        };

        return response()->json(['data' => $this->shaped($company, $changed)]);
    }

    /** Each day of the plan: target and what the line made for the order, with running totals. */
    public function versusActual(string $organization, string $plan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $found = $this->recordIn(Plan::class, $unit, $company, $plan, 'plan');

        return response()->json(['data' => [
            'plan' => $this->presenter->plans($company, collect([$found]))[0],
            'days' => $this->board->versusActual($company, $found),
        ]]);
    }

    /** A requisition for what a planned order is short of (Procurement on; once per order). */
    public function requisition(Request $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.plan', $unit);
        if (strlen($order) !== 26) {
            throw PlanningException::notFound('order');
        }

        return response()->json(['data' => $this->materials->raise($company, $this->unitIds($unit), $order, $request->user())], 201);
    }

    /** @return array<string, mixed> */
    private function shaped($company, Plan $plan): array
    {
        return $this->presenter->plans($company, collect([$plan]), $this->plans->days($company, [$plan->getKey()]))[0];
    }
}
