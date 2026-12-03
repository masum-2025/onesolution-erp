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
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Http\Requests\TargetRequest;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Services\Targets;

/**
 * DL-4a-2: dealer targets of the unit and below, with achievement. Read:
 * trade_schemes.view; made, changed, sent and a draft closed:
 * trade_schemes.edit; approved, sent back and an active target closed:
 * trade_schemes.approve; all at the target's unit. Lines only for dealers
 * the person looks after.
 */
class TargetController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private Targets $targets,
        private DealerDirectory $directory,
        private CommissionPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Target::STATUSES)],
            'period' => ['nullable', Rule::in(Target::PERIODS)],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->targets->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => $this->presenter->targets(collect($page->items()), $request->user()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $target): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->targets->find($company, $this->unitIds($unit), $target);

        return response()->json(['data' => $this->presenter->fullTarget($company, $found, $request->user(), $this->directory->visibleIds($unit, $company, $request->user()))]);
    }

    public function store(TargetRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('trade_schemes.edit', $at);
        $this->checkDealers($unit, $company, $request);
        $target = $this->targets->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->fullTarget($company, $target, $request->user(), $this->directory->visibleIds($unit, $company, $request->user()))],
            $target->wasRecentlyCreated ? 201 : 200);
    }

    public function update(TargetRequest $request, string $organization, string $target): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->targets->find($company, $this->unitIds($unit), $target);
        Gate::authorize('trade_schemes.edit', $this->unitOf($found->unit_id));
        $this->checkDealers($unit, $company, $request);
        $done = $this->targets->update($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->fullTarget($company, $done, $request->user(), $this->directory->visibleIds($unit, $company, $request->user()))]);
    }

    public function step(StepRequest $request, string $organization, string $target, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->targets->find($company, $this->unitIds($unit), $target);
        if (! in_array($step, Targets::STEPS, true)) {
            throw TradeSchemesException::unknownStep();
        }
        $approver = in_array($step, ['approve', 'reject'], true) || ($step === 'close' && $found->status === 'active');
        Gate::authorize($approver ? 'trade_schemes.approve' : 'trade_schemes.edit', $this->unitOf($found->unit_id));
        $done = $this->targets->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->fullTarget($company, $done, $request->user(), $this->directory->visibleIds($unit, $company, $request->user()))]);
    }

    /** Every dealer on the lines must be one the person may see. */
    private function checkDealers(Organization $unit, Organization $company, TargetRequest $request): void
    {
        foreach (array_unique(array_column($request->validated('lines') ?? [], 'dealer_id')) as $dealer) {
            $this->dealerIn($unit, $company, $request->user(), $dealer);
        }
    }
}
