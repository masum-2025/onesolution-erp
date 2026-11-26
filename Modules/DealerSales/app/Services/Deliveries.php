<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Ledger\LedgerEntry;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\Accounting\Services\Customers;
use Modules\Accounting\Services\Ledger;
use Modules\DealerSales\Events\DealerInvoicePosted;
use Modules\DealerSales\Events\PrimaryOrderDelivered;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Models\OrderLine;
use Modules\DealerSales\Models\SalesReturn;
use Modules\Inventory\Services\Stock;

/**
 * Goods sent to a dealer against a confirmed order, from the order's
 * warehouse: all that is still owed, or part of it when rule
 * dealer_sales.allow_partial_delivery allows. Stock leaves through
 * Inventory (at its cost); where the company keeps books, the cost of sales
 * is posted (inventory.cogs / inventory.stock) and a draft invoice is
 * written to the dealer's customer in Accounting (income on
 * dealer_sales.sales, due after the dealer's credit days). A dealer on hold
 * gets nothing. Deliveries are never changed; the same op_id twice is one delivery.
 */
class Deliveries
{
    public const SALES_KEY = 'dealer_sales.sales';

    public function __construct(
        private SalesBooks $books,
        private Numbers $numbers,
        private Orders $orders,
        private Credit $credit,
        private Stock $stock,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, Delivery> */
    public function ofOrder(Organization $company, Order $order): Collection
    {
        return $this->books->query(Delivery::class, $company)->where('order_id', $order->getKey())->orderBy('delivered_on')->orderBy('number')->get();
    }

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds
     */
    public function find(Organization $company, array $unitIds, ?array $dealerIds, string $id): Delivery
    {
        return $this->books->query(Delivery::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds === [] ? ['-'] : $dealerIds))
            ->first() ?? throw DealerSalesException::notFound('delivery');
    }

    /**
     * @param  list<string>  $deliveryIds
     * @return Collection<int, DeliveryLine>
     */
    public function lines(Organization $company, array $deliveryIds): Collection
    {
        return $deliveryIds === [] ? collect() : $this->books->query(DeliveryLine::class, $company)->whereIn('delivery_id', $deliveryIds)->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * @param  array{id: string, name: string, crm_contact_id: ?string, unit_id: string}  $dealer
     * @param  array<string, mixed>  $data  Validated by DeliveryRequest.
     */
    public function deliver(Organization $company, Order $order, array $dealer, array $data, User $actor): Delivery
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Delivery::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $on = isset($data['delivered_on']) ? $this->books->notFuture($company, $data['delivered_on'], 'delivered_on') : $this->books->today($company);
        if ($on->toDateString() < $order->order_on->toDateString()) {
            throw ValidationException::withMessages(['delivered_on' => __('dealer_sales::dealer_sales.validation.before_order')]);
        }

        $delivery = $this->books->transaction($company, function () use ($company, $order, $dealer, $data, $actor, $on) {
            $order = $this->books->locked($company, $order, (int) $data['base_version'], ['confirmed', 'partly_delivered']);
            $summary = $this->credit->summary($company, $dealer);
            if ($summary['on_hold']) {
                throw DealerSalesException::creditBlocked('on_hold', 0, (string) $summary['currency'], $summary['hold_reason']);
            }
            $lines = $this->orders->lines($company, $order)->keyBy(fn (OrderLine $line) => (string) $line->getKey());
            $wanted = $this->wanted($order, $lines, $data['lines'] ?? null);
            $items = collect($this->stock->items($company, $lines->pluck('item_id')->unique()->values()->all(), null, max(1, $lines->count())))->keyBy('id');

            $delivery = new Delivery([
                'organization_id' => $company->getKey(), 'unit_id' => $order->unit_id, 'number' => $this->numbers->next($company, $this->books->unit($order->unit_id), 'delivery'),
                'order_id' => $order->getKey(), 'dealer_id' => $order->dealer_id, 'warehouse_id' => $order->warehouse_id, 'delivered_on' => $on->toDateString(),
                'currency' => $order->currency, 'note' => $data['note'] ?? null, 'delivered_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $delivery->id = (string) Str::ulid();
            $moved = $this->stock->take($company, $order->warehouse_id,
                array_map(fn (string $lineId) => ['item_id' => $lines[$lineId]->item_id, 'quantity_milli' => $wanted[$lineId]], array_keys($wanted)),
                ['module' => 'dealer_sales', 'type' => 'delivery', 'id' => $delivery->id, 'actor_id' => $actor->getKey()], $on);

            $made = [];
            foreach (array_keys($wanted) as $index => $lineId) {
                $line = $lines[$lineId];
                $made[] = [
                    'organization_id' => $company->getKey(), 'delivery_id' => $delivery->id, 'order_line_id' => $lineId, 'item_id' => $line->item_id,
                    'quantity_milli' => $wanted[$lineId], 'unit_price_minor' => $line->unit_price_minor,
                    'amount_minor' => Orders::amount($wanted[$lineId], $line->unit_price_minor), 'cost_minor' => (int) ($moved['lines'][$index] ?? 0),
                ];
                $line->delivered_milli += $wanted[$lineId];
                $line->save();
            }
            $value = array_sum(array_column($made, 'amount_minor'));
            $cost = (int) $moved['cost_minor'];
            $books = $this->customers->available($company);
            $delivery->fill([
                'value_minor' => $value, 'cost_minor' => $cost,
                'journal_id' => $books && $cost > 0 ? $this->costOfSales($company, $delivery, $order, $cost, false) : null,
                'invoice_id' => $books ? $this->invoice($company, $delivery, $order, $dealer, $made, $items, $actor) : null,
            ]);
            $delivery->save();
            foreach ($made as $row) {
                (new DeliveryLine($row))->save();
            }

            $old = $order->only(['status']);
            $order->status = $lines->every(fn (OrderLine $line) => $line->remainingMilli() === 0) ? 'delivered' : 'partly_delivered';
            $order->version++;
            $order->save();
            $this->audit->record('dealer_sales.order_delivered', $delivery, old: $old, new: [
                'number' => $delivery->number, 'order' => $order->number, 'order_status' => $order->status, 'value_minor' => $value, 'cost_minor' => $cost,
                'currency' => $delivery->currency, 'invoice_id' => $delivery->invoice_id, 'lines' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['item_id', 'quantity_milli', 'unit_price_minor'])), $made),
            ], actor: $actor, organizationId: $company->getKey());

            return $delivery;
        });

        PrimaryOrderDelivered::dispatch((string) $company->getKey(), $delivery->dealer_id, $delivery->order_id, (string) $delivery->getKey());
        if ($delivery->invoice_id !== null) {
            DealerInvoicePosted::dispatch((string) $company->getKey(), $delivery->dealer_id, (string) $delivery->getKey(), $delivery->invoice_id);
        }

        return $delivery;
    }

    /**
     * Cost of goods sold up and stock down by what they cost; reversed (goods back) the other way.
     *
     * @param  Delivery|SalesReturn  $source
     */
    public function costOfSales(Organization $company, $source, Order|Delivery $of, int $cost, bool $back): ?string
    {
        $lines = $back
            ? [LedgerLine::debit('inventory.stock', $cost, null), LedgerLine::credit('inventory.cogs', $cost, null)]
            : [LedgerLine::debit('inventory.cogs', $cost, null), LedgerLine::credit('inventory.stock', $cost, null)];
        $type = $back ? 'return' : 'delivery';

        return app(Ledger::class)->post($company, new LedgerEntry(
            opId: "dealer-sales-{$type}-{$source->id}",
            entryDate: $back ? $this->books->today($company)->toDateString() : $source->delivered_on->toDateString(),
            narration: __("dealer_sales::dealer_sales.narration.{$type}", ['number' => $source->number, 'of' => $of->number]),
            sourceModule: 'dealer_sales',
            sourceType: $type,
            sourceId: (string) $source->id,
            currency: $source->currency,
            lines: $lines,
        ))->id;
    }

    /**
     * Quantities to send per order line: those asked (each at most what is still owed), or all still owed.
     *
     * @param  Collection<string, OrderLine>  $lines
     * @param  list<array{order_line_id: string, quantity_milli: int}>|null  $asked
     * @return array<string, int>
     */
    private function wanted(Order $order, Collection $lines, ?array $asked): array
    {
        $owed = $lines->map(fn (OrderLine $line) => $line->remainingMilli())->filter()->all();
        if ($asked === null) {
            $wanted = $owed;
        } else {
            $wanted = [];
            foreach ($asked as $row) {
                $line = $lines[$row['order_line_id']] ?? throw DealerSalesException::notFound('order_line');
                $quantity = (int) $row['quantity_milli'];
                if ($quantity > $line->remainingMilli()) {
                    throw DealerSalesException::overDelivery($line->item_id, $line->remainingMilli());
                }
                if ($quantity > 0) {
                    $wanted[(string) $line->getKey()] = $quantity;
                }
            }
        }
        if ($wanted === []) {
            throw DealerSalesException::nothingToDeliver();
        }
        if ($wanted != $owed && ! $this->books->rule('allow_partial_delivery', $this->books->unit($order->unit_id))) {
            throw DealerSalesException::partialNotAllowed();
        }

        return $wanted;
    }

    /**
     * A draft invoice to the dealer's customer, due after its credit days; none for a dealer without a contact.
     *
     * @param  list<array<string, mixed>>  $made
     * @param  Collection<string, array<string, mixed>>  $items
     */
    private function invoice(Organization $company, Delivery $delivery, Order $order, array $dealer, array $made, Collection $items, User $actor): ?string
    {
        if (($dealer['crm_contact_id'] ?? null) === null) {
            return null;
        }
        $party = $this->customers->forContact($company, $dealer['crm_contact_id'], ['name' => $dealer['name']], $actor);
        $days = (int) $this->credit->summary($company, $dealer)['credit_days'];

        return $this->customers->draftInvoice($company, [
            'party_id' => $party, 'issue_date' => $delivery->delivered_on->toDateString(), 'due_date' => $delivery->delivered_on->addDays($days)->toDateString(),
            'reference' => "{$delivery->number} {$order->number}",
            'notes' => __('dealer_sales::dealer_sales.invoice_note', ['delivery' => $delivery->number, 'order' => $order->number]),
            'income_key' => self::SALES_KEY,
            'lines' => array_map(fn (array $row) => [
                'description' => trim(($items[$row['item_id']]['sku'] ?? '').' '.($items[$row['item_id']]['name'] ?? '')),
                'quantity_milli' => $row['quantity_milli'], 'unit_price_minor' => $row['unit_price_minor'],
            ], $made),
        ], $actor)['id'];
    }
}
