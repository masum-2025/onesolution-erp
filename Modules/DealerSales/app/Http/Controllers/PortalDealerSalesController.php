<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Http\DealerSalesPresenter;
use Modules\DealerSales\Http\OrderPresenter;
use Modules\DealerSales\Services\Credit;
use Modules\DealerSales\Services\DealerLedger;
use Modules\DealerSales\Services\Orders;
use Modules\DealerSales\Services\SalesBooks;

/**
 * A dealer in the client's portal (B2B2C): its own prices today, credit
 * (limit, owed, left, days, hold and why) and security deposit, chosen by
 * the portal record (?record=) the member is linked to. Staff names, the
 * credit requests and other dealers stay out; another dealer is the same 404.
 * Its orders (not drafts) with deliveries, invoices and returns, too.
 */
class PortalDealerSalesController extends Controller
{
    public function __construct(
        private DealerLedger $ledger,
        private CurrentContext $context,
        private PortalAccess $portal,
        private SalesBooks $books,
        private DealerDirectory $directory,
        private Credit $credit,
        private DealerSalesPresenter $presenter,
        private Orders $orders,
        private OrderPresenter $orderPresenter,
    ) {}

    public function show(Request $request): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);
        $credit = $this->credit->summary($company, $dealer);

        return response()->json(['data' => [
            'dealer' => array_intersect_key($dealer, array_flip(['id', 'number', 'name', 'status'])),
            'company' => $company->displayName(),
            'credit' => array_intersect_key($credit, array_flip(['currency', 'limit_minor', 'owed_minor', 'available_minor', 'credit_days', 'on_hold', 'hold_reason'])),
            'deposit' => $this->presenter->depositData($company, $dealer['id'], false),
            'prices' => $this->presenter->dealerPrices($company, $dealer),
        ]]);
    }

    /**
     * The dealer's own orders (newest first, 30) or, with ?order=, one of them
     * with its lines, deliveries (and their invoice) and returns.
     */
    public function orders(Request $request): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);
        $order = $request->validate(['order' => ['nullable', 'string', 'size:26']])['order'] ?? null;
        $mine = $this->orders->list($company, $this->books->subtreeIds($company), [$dealer['id']], [])->where('status', '!=', 'draft');
        if ($order !== null) {
            $found = (clone $mine)->whereKey($order)->first() ?? throw DealerSalesException::notFound('order');

            return response()->json(['data' => $this->orderPresenter->fullOrder($company, $found, $dealer)]);
        }
        $items = $mine->limit(30)->get();
        $lookups = $this->orderPresenter->lookups($company, $items, false);

        return response()->json(['data' => $items->map(fn ($item) => $this->orderPresenter->order($item, $lookups))->values()]);
    }

    /**
     * DL-3a-2: the dealer's own statement between two days (default: this
     * month so far), with its cheques in hand and money on account.
     */
    public function statement(Request $request): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);
        $data = $request->validate([
            'record' => ['nullable', 'string'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $today = $this->books->today($company);

        return response()->json(['data' => $this->ledger->statement($company, $dealer, $data['from'] ?? $today->startOfMonth()->toDateString(), $data['to'] ?? $today->toDateString())]);
    }

    /**
     * The company and the dealer of the portal record (?record=) the member is linked to; anything else is the same 404.
     *
     * @return array{0: Organization, 1: array<string, mixed>}
     */
    private function dealer(Request $request): array
    {
        $record = $request->validate(['record' => ['required', 'string', 'size:26']])['record'];
        if (! $this->portal->isPortal()) {
            throw DealerSalesException::notFound('dealer');
        }
        $membership = $this->context->membership();
        $link = PortalLink::query()->whereKey($record)->where('membership_id', $membership->getKey())->where('organization_id', $membership->organization_id)
            ->where('subject_type', DealerSubjects::KEY)->where('status', PortalLink::ACTIVE)->first();
        $company = $this->books->companyOf($this->context->organization());
        $dealer = $link === null ? null : $this->directory->find($company, $link->subject_id);
        if ($dealer === null) {
            throw DealerSalesException::notFound('dealer');
        }

        return [$company, $dealer];
    }
}
