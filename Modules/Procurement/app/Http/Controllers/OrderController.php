<?php

namespace Modules\Procurement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Services\Bills;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Http\Controllers\Concerns\FindsProcurement;
use Modules\Procurement\Http\ProcurementPresenter;
use Modules\Procurement\Http\Requests\BillRequest;
use Modules\Procurement\Http\Requests\OrderRequest;
use Modules\Procurement\Http\Requests\ReceiveRequest;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Services\Lookups;
use Modules\Procurement\Services\Orders;
use Modules\Procurement\Services\Procurements;
use Modules\Procurement\Services\Receiving;

/**
 * Purchase orders of the warehouses at the unit in the address and below:
 * read (procurement.view); written, submitted, sent, cancelled and closed
 * by a buyer (procurement.manage); approved or sent back by someone else
 * (procurement.approve, never the buyer); goods received by the store
 * (procurement.receive); a delivery billed by a buyer who also buys in
 * Accounting (accounting.buy at the company). Each at the order's unit
 * (its warehouse's).
 */
class OrderController extends Controller
{
    use FindsProcurement;

    public function __construct(
        private Procurements $procurements,
        private Orders $orders,
        private Receiving $receiving,
        private Lookups $lookups,
        private Bills $bills,
        private ProcurementPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:'.implode(',', Order::STATUSES)], 'party_id' => ['nullable', 'string', 'size:26']]);
        $query = $this->procurements->query(Order::class, $company)->whereIn('unit_id', $this->unitIds($unit))->orderByDesc('order_date')->orderByDesc('created_at')->limit(300);
        foreach (['status', 'party_id'] as $key) {
            if (! empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        $orders = $query->get();
        $vendors = $this->lookups->vendors($company, $orders->pluck('party_id')->all());

        return response()->json([
            'data' => $orders->map(fn (Order $order) => $this->presenter->order($company, $order, supplier: $vendors[$order->party_id]['name'] ?? null))->values(),
            'meta' => ['currency' => $this->procurements->currency($company)],
        ]);
    }

    public function store(OrderRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.manage', $this->warehouseUnit($unit, $company, $request->validated('warehouse_id')));

        return response()->json(['data' => $this->full($company, $this->orders->create($company, $request->validated(), $request->user()))], 201);
    }

    public function show(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->full($company, $this->recordIn(Order::class, $unit, $company, $order, 'order'))]);
    }

    public function update(OrderRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Order::class, $unit, $company, $order, 'order');
        Gate::authorize('procurement.manage', $this->unitOf($found->unit_id));
        if ($request->validated('warehouse_id') !== null) {
            Gate::authorize('procurement.manage', $this->warehouseUnit($unit, $company, $request->validated('warehouse_id')));
        }

        return response()->json(['data' => $this->full($company, $this->orders->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user()))]);
    }

    public function step(OrderRequest $request, string $organization, string $order, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Order::class, $unit, $company, $order, 'order');
        $permission = ['submit' => 'procurement.manage', 'send' => 'procurement.manage', 'cancel' => 'procurement.manage', 'close' => 'procurement.manage',
            'approve' => 'procurement.approve', 'reject' => 'procurement.approve'][$step] ?? throw ProcurementException::unknownStep();
        Gate::authorize($permission, $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        $actor = $request->user();

        $changed = match ($step) {
            'submit' => $this->orders->submit($company, $found, $version, $actor),
            'approve' => $this->orders->approve($company, $found, $version, $actor),
            'reject' => $this->orders->reject($company, $found, $version, (string) $request->validated('reason'), $actor),
            'send' => $this->orders->send($company, $found, $version, $actor),
            'cancel' => $this->orders->cancel($company, $found, $version, $actor),
            'close' => $this->orders->close($company, $found, $version, $actor),
        };

        return response()->json(['data' => $this->full($company, $changed)]);
    }

    public function receive(ReceiveRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Order::class, $unit, $company, $order, 'order');
        Gate::authorize('procurement.receive', $this->unitOf($found->unit_id));
        $receipt = $this->receiving->receive($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => [...$this->full($company, $found->fresh()), 'receipt_id' => $receipt->getKey()]], 201);
    }

    public function bill(BillRequest $request, string $organization, string $receipt): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->procurements->query(Receipt::class, $company)->whereKey($receipt)->first() ?? throw ProcurementException::notFound('receipt');
        $order = $this->recordIn(Order::class, $unit, $company, $found->order_id, 'receipt');
        Gate::authorize('procurement.manage', $this->unitOf($order->unit_id));
        // The bill is Accounting's: its buyers' permission at the company too.
        Gate::authorize('accounting.buy', $company);
        $billed = $this->receiving->bill($company, $found, (int) $request->validated('base_version'), $request->validated('issue_date'), $request->user());

        return response()->json(['data' => $this->presenter->receipt($billed, $this->receiving->linesOf($company, $billed))]);
    }

    /** The warehouse's unit, at or below the one in the address. */
    private function warehouseUnit(Organization $unit, Organization $company, string $warehouseId): Organization
    {
        $warehouse = $this->lookups->warehouse($company, $warehouseId);
        if (! in_array($warehouse['unit_id'], $this->unitIds($unit), true)) {
            throw ProcurementException::notFound('warehouse');
        }

        return $this->unitOf($warehouse['unit_id']);
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, Order $order): array
    {
        $at = $this->unitOf($order->unit_id);
        $manages = Gate::allows('procurement.manage', $at);
        $approves = Gate::allows('procurement.approve', $at) && ! in_array(auth()->id(), [$order->created_by, $order->submitted_by], true);
        $bills = $manages && Gate::allows('accounting.buy', $company) && $this->bills->available($company);
        $receipts = $this->receiving->receiptsOf($company, $order)->map(fn (Receipt $receipt) => $this->presenter->receipt($receipt, $this->receiving->linesOf($company, $receipt), [
            'bill' => $bills && $receipt->inventory_document_id !== null && $receipt->bill_id === null,
        ]))->values()->all();
        $received = collect($receipts)->isNotEmpty();

        return $this->presenter->order($company, $order, $this->orders->linesOf($company, $order), $receipts, [
            'edit' => $order->status === 'draft' && $manages,
            'submit' => $order->status === 'draft' && $manages,
            'approve' => $order->status === 'submitted' && $approves,
            'reject' => $order->status === 'submitted' && $approves,
            'send' => $order->status === 'approved' && $manages,
            'receive' => in_array($order->status, Order::RECEIVABLE, true) && Gate::allows('procurement.receive', $at),
            'cancel' => in_array($order->status, ['draft', 'submitted', 'approved', 'sent'], true) && ! $received && $manages,
            'close' => $order->status === 'partly_received' && $manages,
        ], $this->lookups->vendors($company, [$order->party_id])[$order->party_id]['name'] ?? null);
    }
}
