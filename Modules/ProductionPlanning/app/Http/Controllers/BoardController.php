<?php

namespace Modules\ProductionPlanning\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\ProductionPlanning\Http\Controllers\Concerns\FindsPlanning;
use Modules\ProductionPlanning\Http\PlanningPresenter;
use Modules\ProductionPlanning\Services\Board;
use Modules\ProductionPlanning\Services\Materials;
use Modules\ProductionPlanning\Services\Planner;

/**
 * What the planner looks at, for the unit and below (production_planning.view):
 * the plan board between two days, orders still to plan, plans late for
 * their ship date, and material shortages (MRP).
 */
class BoardController extends Controller
{
    use FindsPlanning;

    /** The board shows at most this many days at once. */
    private const MAX_DAYS = 92;

    public function __construct(private Planner $planner, private Board $board, private Materials $materials, private PlanningPresenter $presenter) {}

    public function board(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        [$from, $to] = $this->range($request, $company, 27, self::MAX_DAYS);
        $board = $this->board->of($company, $this->unitIds($unit), $from, $to);

        return response()->json([
            'data' => ['lines' => $board['lines'], 'plans' => $this->presenter->plans($company, $board['plans'], $board['days'])],
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'today' => $this->planner->today($company)->toDateString()],
        ]);
    }

    public function unplanned(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);

        return response()->json(['data' => $this->board->unplanned($company, $this->unitIds($unit))]);
    }

    public function late(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        $rows = $this->board->late($company, $this->unitIds($unit), ! $request->boolean('late_only'));

        return response()->json(['data' => $this->presenter->plans($company, collect(array_column($rows, 'plan')))]);
    }

    public function mrp(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('production_planning.view', $unit);
        [$from, $to] = $this->range($request, $company, (int) $this->planner->rule('horizon_days', $unit), 366);

        return response()->json([
            'data' => $this->materials->shortages($company, $this->unitIds($unit), $from, $to),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} From (default today) to (default from + the default days), at most the max days. */
    private function range(Request $request, $company, int $defaultDays, int $maxDays): array
    {
        $query = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = isset($query['from']) ? CarbonImmutable::parse($query['from'], 'UTC') : $this->planner->today($company);
        $to = isset($query['to']) ? CarbonImmutable::parse($query['to'], 'UTC') : $from->addDays($defaultDays);
        if ($to->lt($from)) {
            $to = $from;
        }

        return [$from, $to->gt($from->addDays($maxDays - 1)) ? $from->addDays($maxDays - 1) : $to];
    }
}
