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
use Modules\DealerSales\Http\OrderPresenter;
use Modules\DealerSales\Http\Requests\DeliveryRequest;
use Modules\DealerSales\Http\Requests\OrderRequest;
use Modules\DealerSales\Http\Requests\StepRequest;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Services\Deliveries;
use Modules\DealerSales\Services\Orders;
use Modules\DealerSales\Services\SuggestedOrders;

/**
 * Dealers' primary orders of the unit and below, for dealers of the
 * territories the person looks after. Read: dealer_sales.view; made,
 * changed, sent and cancelled: dealer_sales.edit; approved over the credit
 * limit or sent back: dealer_sales.approve; delivered: dealer_sales.deliver;
 * all at the order's unit.
 */
class OrderController extends Controller
{
    use FindsSalesRecords;

    public function __construct(
        private Orders $orders,
        private Deliveries $deliveries,
        private SuggestedOrders $suggested,
        private DealerDirectory $directory,
        private OrderPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Order::STATUSES)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'q' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->orders->list($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $filters)->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $lookups = $this->presenter->lookups($company, $items);

        return response()->json([
            'data' => $items->map(fn (Order $order) => $this->presenter->order($order, $lookups, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->find($unit, $company, $request, $order);

        return response()->json(['data' => $this->full($company, $found, $request)]);
    }

    public function store(OrderRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $dealer = $this->dealerIn($unit, $company, $request->user(), (string) $request->validated('dealer_id'));
        Gate::authorize('dealer_sales.edit', $this->unitOf($dealer['unit_id']));
        $order = $this->orders->create($company, $dealer, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $order, $request)], $order->wasRecentlyCreated ? 201 : 200);
    }

    public function update(OrderRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $request, $order);
        Gate::authorize('dealer_sales.edit', $this->unitOf($found->unit_id));
        $done = $this->orders->update($company, $found, $this->dealerOf($company, $found), $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $done, $request)]);
    }

    public function step(StepRequest $request, string $organization, string $order, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $request, $order);
        if (! in_array($step, Orders::STEPS, true)) {
            throw DealerSalesException::unknownStep();
        }
        Gate::authorize(in_array($step, ['approve', 'reject'], true) ? 'dealer_sales.approve' : 'dealer_sales.edit', $this->unitOf($found->unit_id));
        $done = $this->orders->step($company, $found, $this->dealerOf($company, $found), $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->full($company, $done, $request)]);
    }

    public function deliver(DeliveryRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $request, $order);
        Gate::authorize('dealer_sales.deliver', $this->unitOf($found->unit_id));
        $delivery = $this->deliveries->deliver($company, $found, $this->dealerOf($company, $found), $request->validated(), $request->user());
        $fresh = $this->orders->find($company, $this->unitIds($unit), null, $found->getKey());

        return response()->json(['data' => [...$this->full($company, $fresh, $request), 'delivery_id' => $delivery->getKey()]], $delivery->wasRecentlyCreated ? 201 : 200);
    }

    /** What the dealer should order to hold the stock norm days, priced at its prices today. */
    public function suggested(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);

        return response()->json(['data' => $this->suggested->for($company, $this->dealerIn($unit, $company, $request->user(), $dealer))]);
    }

    private function find(Organization $unit, Organization $company, Request $request, string $id): Order
    {
        return $this->orders->find($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $id);
    }

    /** @return list<string>|null */
    private function visibleDealers(Organization $unit, Organization $company, Request $request): ?array
    {
        return $this->directory->visibleIds($unit, $company, $request->user());
    }

    /** @return array<string, mixed> */
    private function dealerOf(Organization $company, Order $order): array
    {
        return $this->directory->find($company, $order->dealer_id) ?? throw DealerSalesException::notFound('dealer');
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, Order $order, Request $request): array
    {
        return $this->presenter->fullOrder($company, $order, $this->dealerOf($company, $order), $request->user());
    }
}
