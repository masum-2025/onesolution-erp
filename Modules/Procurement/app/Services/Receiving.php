<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Bills;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Events\GoodsReceived;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Models\ReceiptLine;

/**
 * Goods coming in against a purchase order, in as many deliveries as it
 * takes. What is accepted goes into stock through Inventory (a posted goods
 * receipt at the order's prices, against goods received not billed); what
 * is rejected is only counted. No more than ordered plus the unit's rule
 * procurement.over_receipt_percent. The op id makes a delivery safe to send
 * again from a phone that lost its signal: the same receipt comes back.
 *
 * The supplier's bill: a draft in Accounting made from a receipt, once.
 */
class Receiving
{
    public function __construct(
        private Procurements $procurements,
        private Lookups $lookups,
        private Orders $orders,
        private Stock $stock,
        private Bills $bills,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{op_id: string, received_on: string, delivery_note?: string|null, lines: list<array<string, mixed>>}  $data  Validated by ReceiveRequest.
     */
    public function receive(Organization $company, Order $order, int $baseVersion, array $data, User $actor): Receipt
    {
        $done = $this->procurements->query(Receipt::class, $company)->where('op_id', $data['op_id'])->first();
        if ($done !== null) {
            if ($done->order_id !== $order->getKey()) {
                throw ProcurementException::notFound('receipt');
            }

            return $done;
        }

        $receipt = $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $data, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, Order::RECEIVABLE);
            $lines = $this->orders->linesOf($company, $order)->keyBy('id');
            $percent = (int) $this->procurements->rule('over_receipt_percent', $this->procurements->unit($order->unit_id));
            $items = $this->lookups->items($company, $lines->pluck('item_id')->all());
            $errors = [];
            $any = false;
            foreach ($data['lines'] as $index => $row) {
                $line = $lines[$row['order_line_id']] ?? null;
                if ($line === null) {
                    $errors["lines.{$index}.order_line_id"] = __('procurement::procurement.validation.order_line');

                    continue;
                }
                $accepted = (int) $row['quantity_milli'];
                $any = $any || $accepted > 0 || (int) ($row['rejected_milli'] ?? 0) > 0;
                $most = intdiv($line->quantity_milli * (100 + $percent), 100);
                if ($line->received_milli + $accepted > $most) {
                    throw ProcurementException::overReceipt($items[$line->item_id]['sku'] ?? $line->item_id, self::quantity(max(0, $most - $line->received_milli)));
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            if (! $any) {
                throw ProcurementException::nothingReceived();
            }

            $receipt = new Receipt;
            $receipt->fill([
                'organization_id' => $company->getKey(), 'order_id' => $order->getKey(), 'received_on' => $data['received_on'],
                'delivery_note' => $data['delivery_note'] ?? null, 'received_by' => $actor->getKey(), 'op_id' => $data['op_id'], 'version' => 1,
            ])->save();

            // Into stock: only what was accepted, at the order's price.
            $stockLines = [];
            $positions = [];
            foreach ($data['lines'] as $index => $row) {
                $line = $lines[$row['order_line_id']];
                (new ReceiptLine)->fill([
                    'organization_id' => $company->getKey(), 'receipt_id' => $receipt->getKey(), 'order_line_id' => $line->getKey(),
                    'quantity_milli' => (int) $row['quantity_milli'], 'rejected_milli' => (int) ($row['rejected_milli'] ?? 0),
                    'batch_number' => $row['batch_number'] ?? null, 'expires_on' => $row['expires_on'] ?? null,
                ])->save();
                $line->forceFill(['received_milli' => $line->received_milli + (int) $row['quantity_milli'], 'rejected_milli' => $line->rejected_milli + (int) ($row['rejected_milli'] ?? 0)])->save();
                if ((int) $row['quantity_milli'] > 0) {
                    $positions[] = $index;
                    $stockLines[] = ['item_id' => $line->item_id, 'quantity_milli' => (int) $row['quantity_milli'], 'unit_cost_minor' => $line->unit_price_minor,
                        'batch_number' => $row['batch_number'] ?? null, 'expires_on' => $row['expires_on'] ?? null];
                }
            }
            if ($stockLines !== []) {
                $supplier = $this->lookups->vendors($company, [$order->party_id])[$order->party_id]['name'] ?? null;
                $reference = trim($order->number.' '.($data['delivery_note'] ?? ''));
                try {
                    $grn = $this->stock->receiveGoods($company, $order->warehouse_id, $stockLines,
                        ['date' => $data['received_on'], 'op_id' => "procurement:{$receipt->getKey()}", 'counterparty' => $supplier, 'reference' => $reference], $actor);
                } catch (ValidationException $e) {
                    // Inventory names its own lines; give the person the line they sent.
                    throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [
                        preg_replace_callback('/^lines\.(\d+)\./', fn ($m) => 'lines.'.$positions[(int) $m[1]].'.', $key) => $messages,
                    ])->all());
                }
                $receipt->forceFill(['inventory_document_id' => $grn['id'], 'grn_number' => $grn['number'], 'value_minor' => $grn['value_minor']])->save();
            }

            $complete = $lines->every(fn (OrderLine $line) => $line->received_milli >= $line->quantity_milli);
            $order->forceFill(['status' => $complete ? 'received' : 'partly_received', 'version' => $order->version + 1])->save();
            $this->audit->record('procurement.goods_received', $receipt, new: [
                'order_id' => $order->getKey(), 'order_number' => $order->number, 'grn_number' => $receipt->grn_number, 'value_minor' => $receipt->value_minor,
                'order_status' => $order->status,
            ], actor: $actor, organizationId: $company->getKey());

            return $receipt;
        });
        GoodsReceived::dispatch($company->getKey(), $order->getKey(), $receipt->getKey());

        return $receipt;
    }

    /** The supplier's draft bill in Accounting for what this delivery put in stock, once. */
    public function bill(Organization $company, Receipt $receipt, int $baseVersion, ?string $issueDate, User $actor): Receipt
    {
        if (! $this->bills->available($company)) {
            throw ProcurementException::billsUnavailable();
        }

        return $this->procurements->transaction($company, function () use ($company, $receipt, $baseVersion, $issueDate, $actor) {
            $receipt = $this->procurements->query(Receipt::class, $company)->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();
            if ($receipt->version !== $baseVersion) {
                throw ProcurementException::versionConflict(['version' => $receipt->version]);
            }
            if ($receipt->inventory_document_id === null || $receipt->bill_id !== null) {
                throw ProcurementException::notBillable();
            }
            $order = $this->procurements->query(Order::class, $company)->findOrFail($receipt->order_id);
            $bill = $this->stock->billGoods($company, $receipt->inventory_document_id, $order->party_id, $issueDate, $actor);
            $receipt->forceFill(['bill_id' => $bill['bill_id'], 'billed_at' => now(), 'version' => $receipt->version + 1])->save();
            $this->audit->record('procurement.receipt_billed', $receipt, new: ['order_id' => $order->getKey(), 'grn_number' => $receipt->grn_number, 'bill_id' => $bill['bill_id']],
                actor: $actor, organizationId: $company->getKey());

            return $receipt;
        });
    }

    /** @return Collection<int, Receipt> */
    public function receiptsOf(Organization $company, Order $order): Collection
    {
        return $this->procurements->query(Receipt::class, $company)->where('order_id', $order->getKey())->orderBy('created_at')->get();
    }

    /** @return Collection<int, ReceiptLine> */
    public function linesOf(Organization $company, Receipt $receipt): Collection
    {
        return $this->procurements->query(ReceiptLine::class, $company)->where('receipt_id', $receipt->getKey())->get();
    }

    /** Thousandths as a plain number for messages ("12.5"). */
    public static function quantity(int $milli): string
    {
        $fraction = $milli % 1000;

        return intdiv($milli, 1000).($fraction === 0 ? '' : '.'.rtrim(sprintf('%03d', $fraction), '0'));
    }
}
