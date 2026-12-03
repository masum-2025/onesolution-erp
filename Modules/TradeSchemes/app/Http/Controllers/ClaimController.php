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
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Models\Claim;
use Modules\TradeSchemes\Services\Claims;
use Modules\TradeSchemes\Services\Schemes;

/**
 * DL-4a-2: claims owed to dealers of the unit and below, only for dealers
 * the person looks after. Read: trade_schemes.view; approved and sent back:
 * trade_schemes.approve; settled (a draft credit note) and an ended
 * scheme's cash-back claimed: trade_schemes.settle; at the claim's unit.
 */
class ClaimController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private Claims $claims,
        private Schemes $schemes,
        private DealerDirectory $directory,
        private CommissionPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Claim::STATUSES)],
            'kind' => ['nullable', Rule::in(Claim::KINDS)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'scheme_id' => ['nullable', 'string', 'size:26'],
            'run_id' => ['nullable', 'string', 'size:26'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->claims->list($company, $this->unitIds($unit), $this->directory->visibleIds($unit, $company, $request->user()), $filters)->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => $this->presenter->claims($company, collect($page->items()), $request->user()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $claim): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->claims->find($company, $this->unitIds($unit), $this->directory->visibleIds($unit, $company, $request->user()), $claim);

        return response()->json(['data' => $this->presenter->claims($company, collect([$found]), $request->user())[0]]);
    }

    public function step(StepRequest $request, string $organization, string $claim, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->claims->find($company, $this->unitIds($unit), $this->directory->visibleIds($unit, $company, $request->user()), $claim);
        if (! in_array($step, Claims::STEPS, true)) {
            throw TradeSchemesException::unknownStep();
        }
        Gate::authorize($step === 'settle' ? 'trade_schemes.settle' : 'trade_schemes.approve', $this->unitOf($found->unit_id));
        $done = $this->claims->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->claims($company, collect([$done]), $request->user())[0]]);
    }

    /** The cash-back still owed on an ended scheme, as claims (e.g. goods delivered after it ended). */
    public function fromScheme(Request $request, string $organization, string $scheme): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->schemes->find($company, $this->unitIds($unit), $scheme);
        Gate::authorize('trade_schemes.settle', $this->unitOf($found->unit_id));
        if ($this->claims->fromScheme($company, $found, $request->user()) === 0) {
            throw TradeSchemesException::nothingToClaim();
        }
        $made = $this->claims->list($company, $this->unitIds($unit), null, ['scheme_id' => $found->getKey()])->get();

        return response()->json(['data' => $this->presenter->claims($company, $made, $request->user())], 201);
    }
}
