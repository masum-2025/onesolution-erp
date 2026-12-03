<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Http\DealerSalesPresenter;
use Modules\DealerSales\Http\Requests\CreditChangeRequest;
use Modules\DealerSales\Http\Requests\DepositRequest;
use Modules\DealerSales\Http\Requests\PriceListRequest;
use Modules\DealerSales\Models\CreditRequest;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Deposit;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Models\SalesReturn;
use Modules\DealerSales\Services\Credit;
use Modules\DealerSales\Services\Deposits;
use Modules\DealerSales\Services\SalesBooks;
use Modules\Inventory\Services\Stock;

/**
 * One dealer's prices, credit and security deposit, for a dealer the person
 * may see. Read: dealer_sales.view; asking for a credit change:
 * dealer_sales.edit; recording and undoing deposits: dealer_sales.deposits;
 * all at the dealer's unit.
 */
class DealerCreditController extends Controller
{
    use FindsSalesRecords;

    public function __construct(
        private SalesBooks $books,
        private Credit $credit,
        private Deposits $deposits,
        private DealerSalesPresenter $presenter,
        private Stock $stock,
    ) {}

    /** Rules and choices for the screens: how the credit check works here, default days, currency, deposit kinds. */
    public function lookups(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);

        return response()->json(['data' => [
            'currency' => $this->books->currency($company),
            'credit_check' => (string) $this->books->rule('credit_check', $unit),
            'default_credit_days' => (int) $this->books->rule('default_credit_days', $unit),
            'credit_kinds' => CreditRequest::KINDS,
            'deposit_kinds' => Deposit::KINDS,
            'deposit_methods' => Deposit::METHODS,
            // DL-2: orders, deliveries and returns.
            'warehouses' => $this->stock->warehouses($company),
            'order_statuses' => Order::STATUSES,
            'return_kinds' => SalesReturn::KINDS,
            'return_statuses' => SalesReturn::STATUSES,
            'allow_partial_delivery' => (bool) $this->books->rule('allow_partial_delivery', $unit),
            'approval_over_limit_pct' => (int) $this->books->rule('approval_over_limit_pct', $unit),
            // DL-3a-1: collections.
            'collection_methods' => array_values((array) $this->books->rule('collection_methods', $unit)),
            'mfs_providers' => array_values((array) $this->books->rule('mfs_providers', $unit)),
            'collection_statuses' => DealerCollection::STATUSES,
            'return_window_days' => (int) $this->books->rule('return_window_days', $unit),
            'stock_norm_days' => (int) $this->books->rule('stock_norm_days', $unit),
        ]]);
    }

    /** The dealer's credit (limit, days, hold, owed, left), its open request, deposit held and recent changes. */
    public function show(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        $requests = $this->credit->requests($company, $this->unitIds($unit), $found['id'], null)->limit(30)->get();
        $users = $this->presenter->userNames($requests->flatMap(fn (CreditRequest $item) => [$item->requested_by, $item->decided_by])->filter()->values()->all());

        return response()->json(['data' => [
            'dealer' => array_intersect_key($found, array_flip(['id', 'number', 'name', 'status'])),
            'credit' => $this->credit->summary($company, $found),
            'deposit_minor' => $this->deposits->balance($company, $found['id']),
            'requests' => $requests->map(fn (CreditRequest $item) => $this->presenter->creditRequest($item, $users))->values(),
        ]]);
    }

    /** Whether an amount fits the dealer's credit now (ok / warn / block, and what to pay first). */
    public function check(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $amount = (int) $request->validate(['amount_minor' => ['required', 'integer', 'min:0', 'max:'.PriceListRequest::MAX_MINOR]])['amount_minor'];

        return response()->json(['data' => $this->credit->check($company, $this->dealerIn($unit, $company, $request->user(), $dealer), $amount)]);
    }

    public function requestChange(CreditChangeRequest $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_sales.edit', $this->unitOf($found['unit_id']));
        $made = $this->credit->request($company, $found, $request->validated(), $request->user());
        $users = $this->presenter->userNames(array_values(array_filter([$made->requested_by, $made->decided_by])));

        return response()->json(['data' => [
            'request' => $this->presenter->creditRequest($made, $users),
            'credit' => $this->credit->summary($company, $found),
        ]], $made->wasRecentlyCreated ? 201 : 200);
    }

    /** The dealer's prices today with the price waterfall and margin. */
    public function prices(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        $filters = $request->validate(['item_id' => ['nullable', 'string', 'size:26'], 'on' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->presenter->dealerPrices($company, $found, $filters['item_id'] ?? null, $filters['on'] ?? null)]);
    }

    public function deposits(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);

        return response()->json(['data' => $this->presenter->depositData($company, $found['id'], true)]);
    }

    public function storeDeposit(DepositRequest $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_sales.deposits', $this->unitOf($found['unit_id']));
        $entry = $this->deposits->record($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->depositData($company, $found['id'], true)], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function reverseDeposit(DepositRequest $request, string $organization, string $dealer, string $deposit): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_sales.deposits', $this->unitOf($found['unit_id']));
        $this->deposits->reverse($company, $this->deposits->find($company, $found['id'], $deposit), (string) $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->depositData($company, $found['id'], true)], 201);
    }
}
