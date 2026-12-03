<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\CommissionPresenter;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Http\Requests\CommissionPlanRequest;
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Services\CommissionPlans;

/**
 * DL-4a-2: dealer commission plans of the unit and below. Read:
 * trade_schemes.view; made, changed, sent and a draft ended:
 * trade_schemes.edit; approved, sent back and an active plan ended:
 * trade_schemes.approve; all at the plan's unit.
 */
class CommissionPlanController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private CommissionPlans $plans,
        private DealerDirectory $directory,
        private CommissionPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CommissionPlan::STATUSES)],
            'basis' => ['nullable', Rule::in(CommissionPlan::BASES)],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->plans->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (CommissionPlan $plan) => $this->presenter->plan($company, $plan, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $plan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);

        return response()->json(['data' => $this->presenter->plan($company, $this->plans->find($company, $this->unitIds($unit), $plan), $request->user(), true)]);
    }

    public function store(CommissionPlanRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('trade_schemes.edit', $at);
        $this->checkGroup($company, $request);
        $plan = $this->plans->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->plan($company, $plan, $request->user(), true)], $plan->wasRecentlyCreated ? 201 : 200);
    }

    public function update(CommissionPlanRequest $request, string $organization, string $plan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->plans->find($company, $this->unitIds($unit), $plan);
        Gate::authorize('trade_schemes.edit', $this->unitOf($found->unit_id));
        $this->checkGroup($company, $request);

        return response()->json(['data' => $this->presenter->plan($company, $this->plans->update($company, $found, $request->validated(), $request->user()), $request->user(), true)]);
    }

    public function step(StepRequest $request, string $organization, string $plan, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->plans->find($company, $this->unitIds($unit), $plan);
        if (! in_array($step, CommissionPlans::STEPS, true)) {
            throw TradeSchemesException::unknownStep();
        }
        $approver = in_array($step, ['approve', 'reject'], true) || ($step === 'end' && $found->status === 'active');
        Gate::authorize($approver ? 'trade_schemes.approve' : 'trade_schemes.edit', $this->unitOf($found->unit_id));
        $done = $this->plans->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->plan($company, $done, $request->user(), true)]);
    }

    /** A tier or a territory named on the plan must be the company's. */
    private function checkGroup(Organization $company, CommissionPlanRequest $request): void
    {
        $data = $request->validated();
        if (($data['tier_id'] ?? null) !== null && ! $this->directory->hasTier($company, $data['tier_id'])) {
            throw TradeSchemesException::notFound('tier');
        }
        if (($data['territory_id'] ?? null) !== null && ! $this->directory->hasTerritory($company, $data['territory_id'])) {
            throw TradeSchemesException::notFound('territory');
        }
    }
}
