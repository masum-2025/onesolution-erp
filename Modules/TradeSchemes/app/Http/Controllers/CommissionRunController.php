<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\CommissionPresenter;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Http\Requests\CommissionRunRequest;
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Services\CommissionPlans;
use Modules\TradeSchemes\Services\CommissionRuns;

/**
 * DL-4a-2: commission runs of the unit and below. Read: trade_schemes.view;
 * worked out, sent and a draft sent back: trade_schemes.settle; approved
 * (claims made) and sent back: trade_schemes.approve; at the plan's unit.
 * Lines only for dealers the person looks after.
 */
class CommissionRunController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private CommissionRuns $runs,
        private CommissionPlans $plans,
        private DealerDirectory $directory,
        private CommissionPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CommissionRun::STATUSES)],
            'plan_id' => ['nullable', 'string', 'size:26'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->runs->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (CommissionRun $run) => $this->presenter->run($company, $run, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $run): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->runs->find($company, $this->unitIds($unit), $run);

        return response()->json(['data' => $this->presenter->run($company, $found, $request->user(), true, $this->directory->visibleIds($unit, $company, $request->user()))]);
    }

    public function store(CommissionRunRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $plan = $this->plans->find($company, $this->unitIds($unit), $request->validated('plan_id'));
        Gate::authorize('trade_schemes.settle', $this->unitOf($plan->unit_id));
        $run = $this->runs->create($company, $plan, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->run($company, $run, $request->user(), true, $this->directory->visibleIds($unit, $company, $request->user()))],
            $run->wasRecentlyCreated ? 201 : 200);
    }

    public function step(StepRequest $request, string $organization, string $run, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->runs->find($company, $this->unitIds($unit), $run);
        if (! in_array($step, CommissionRuns::STEPS, true)) {
            throw TradeSchemesException::unknownStep();
        }
        $approver = $step === 'approve' || ($step === 'reject' && $found->status === 'pending');
        Gate::authorize($approver ? 'trade_schemes.approve' : 'trade_schemes.settle', $this->unitOf($found->unit_id));
        $done = $this->runs->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->run($company, $done, $request->user(), true, $this->directory->visibleIds($unit, $company, $request->user()))]);
    }
}
