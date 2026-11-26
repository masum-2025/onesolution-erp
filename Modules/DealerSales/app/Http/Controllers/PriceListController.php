<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Http\DealerSalesPresenter;
use Modules\DealerSales\Http\Requests\PriceListRequest;
use Modules\DealerSales\Http\Requests\StepRequest;
use Modules\DealerSales\Models\PriceList;
use Modules\DealerSales\Services\PriceLists;
use Modules\Inventory\Services\Stock;

/**
 * Dealer price lists of the unit and below. Read: dealer_sales.view; made,
 * changed, sent for approval, copied, and a draft archived:
 * dealer_sales.edit; approved, sent back and an active list archived:
 * dealer_sales.approve; all at the list's unit. A list for one dealer only
 * for a dealer the person may see.
 */
class PriceListController extends Controller
{
    use FindsSalesRecords;

    public function __construct(
        private PriceLists $lists,
        private DealerDirectory $directory,
        private DealerSalesPresenter $presenter,
        private Stock $stock,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(PriceList::STATUSES)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->lists->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $lookups = $this->presenter->listLookups($company, $items);

        return response()->json([
            'data' => $items->map(fn (PriceList $list) => $this->presenter->priceList($list, $lookups))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Active items to put on a list (by SKU or name), for someone who may change price lists. */
    public function items(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.edit', $unit);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? null;

        return response()->json(['data' => array_map(fn (array $item) => [
            'id' => $item['id'], 'sku' => $item['sku'], 'name' => $item['name'], 'sale_price_minor' => $item['sale_price_minor'],
        ], array_slice($this->stock->items($company, null, $search, 500), 0, 30))]);
    }

    public function show(Request $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);

        return response()->json(['data' => $this->full($company, $this->lists->find($company, $this->unitIds($unit), $list), $request)]);
    }

    public function store(PriceListRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('dealer_sales.edit', $at);
        $this->checkTargets($unit, $company, $request);
        $list = $this->lists->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $list, $request)], $list->wasRecentlyCreated ? 201 : 200);
    }

    public function update(PriceListRequest $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->lists->find($company, $this->unitIds($unit), $list);
        Gate::authorize('dealer_sales.edit', $this->unitOf($found->unit_id));
        $this->checkTargets($unit, $company, $request);

        return response()->json(['data' => $this->full($company, $this->lists->update($company, $found, $request->validated(), $request->user()), $request)]);
    }

    public function step(StepRequest $request, string $organization, string $list, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->lists->find($company, $this->unitIds($unit), $list);
        if (! in_array($step, PriceLists::STEPS, true)) {
            throw DealerSalesException::unknownStep();
        }
        $approver = in_array($step, ['approve', 'reject'], true) || ($step === 'archive' && $found->status === 'active');
        Gate::authorize($approver ? 'dealer_sales.approve' : 'dealer_sales.edit', $this->unitOf($found->unit_id));
        $done = $this->lists->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->full($company, $done, $request)], $step === 'copy' ? 201 : 200);
    }

    /** A tier, a territory or a dealer named on the list must be the company's; a dealer one the person may see. */
    private function checkTargets(Organization $unit, Organization $company, PriceListRequest $request): void
    {
        $data = $request->validated();
        if (($data['tier_id'] ?? null) !== null && ! $this->directory->hasTier($company, $data['tier_id'])) {
            throw DealerSalesException::notFound('tier');
        }
        if (($data['territory_id'] ?? null) !== null && ! $this->directory->hasTerritory($company, $data['territory_id'])) {
            throw DealerSalesException::notFound('territory');
        }
        if (($data['dealer_id'] ?? null) !== null) {
            $this->dealerIn($unit, $company, $request->user(), $data['dealer_id']);
        }
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, PriceList $list, Request $request): array
    {
        return [
            ...$this->presenter->priceList($list, $this->presenter->listLookups($company, collect([$list])), $request->user()),
            'lines' => $this->presenter->lines($company, $this->lists->lines($company, $list)),
        ];
    }
}
