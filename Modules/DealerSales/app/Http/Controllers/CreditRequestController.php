<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Http\DealerSalesPresenter;
use Modules\DealerSales\Http\Requests\StepRequest;
use Modules\DealerSales\Models\CreditRequest;
use Modules\DealerSales\Services\Credit;

/**
 * Credit changes waiting for approval (and past ones) of the unit and below,
 * for dealers the person may see. Read: dealer_sales.view; approve and send
 * back: dealer_sales.approve (never one's own request); take back one's own:
 * dealer_sales.edit; at the dealer's unit.
 */
class CreditRequestController extends Controller
{
    use FindsSalesRecords;

    public function __construct(
        private Credit $credit,
        private DealerDirectory $directory,
        private DealerSalesPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CreditRequest::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        // Only dealers in the person's territories.
        $page = $this->credit->requests($company, $this->unitIds($unit), null, $filters['status'] ?? null, $this->directory->visibleIds($unit, $company, $request->user()))
            ->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $dealers = $this->directory->names($company, $items->pluck('dealer_id')->all());
        $users = $this->presenter->userNames($items->flatMap(fn (CreditRequest $item) => [$item->requested_by, $item->decided_by])->filter()->values()->all());

        return response()->json([
            'data' => $items->map(fn (CreditRequest $item) => $this->presenter->creditRequest($item, $users, $dealers))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function step(StepRequest $request, string $organization, string $creditRequest, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->credit->findRequest($company, $this->unitIds($unit), $creditRequest);
        $this->dealerIn($unit, $company, $request->user(), $found->dealer_id);
        if (! in_array($step, Credit::STEPS, true)) {
            throw DealerSalesException::unknownStep();
        }
        Gate::authorize($step === 'cancel' ? 'dealer_sales.edit' : 'dealer_sales.approve', $this->unitOf($found->unit_id));
        $note = $request->validated('reason');
        if ($step === 'reject' && ($note === null || trim($note) === '')) {
            throw ValidationException::withMessages(['reason' => __('dealer_sales::dealer_sales.validation.reason_needed')]);
        }
        $done = $this->credit->decide($company, $found, $step, (int) $request->validated('base_version'), $note, $request->user());
        $users = $this->presenter->userNames(array_values(array_filter([$done->requested_by, $done->decided_by])));

        return response()->json(['data' => $this->presenter->creditRequest($done, $users, $this->directory->names($company, [$done->dealer_id]))]);
    }
}
