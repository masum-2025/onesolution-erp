<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Procurement\Events\PurchaseOrderApproved;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Quote;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\RequisitionLine;
use Modules\Procurement\Projects\ProjectLinks;

/**
 * Purchase orders: one supplier (an Accounting vendor), one warehouse
 * (Inventory), in the company's currency. The order belongs to the
 * warehouse's unit: its rules and permissions are taken there.
 *
 * Submitting checks the unit's rules: approved suppliers only, enough
 * quotes for a big order (procurement.min_quotes above
 * procurement.min_quotes_above), and approval by someone else above
 * procurement.po_approval_above. Approved orders count against their
 * requisitions' lines.
 */
class Orders
{
    public function __construct(
        private Procurements $procurements,
        private Lookups $lookups,
        private Numbers $numbers,
        private Requisitions $requisitions,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated by OrderRequest (or an award).
     */
    public function create(Organization $company, array $data, User $actor): Order
    {
        if (! empty($data['op_id'])) {
            $existing = $this->procurements->query(Order::class, $company)->where('op_id', $data['op_id'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $warehouse = $this->activeWarehouse($company, $data['warehouse_id']);
        $unit = $this->procurements->unit($warehouse['unit_id']);
        $this->lookups->supplier($company, $unit, $data['party_id']);
        $this->checkLines($company, $data['lines']);
        $this->checkProject($company, $data['project_id'] ?? null, null, $actor);

        return $this->procurements->transaction($company, function () use ($company, $data, $warehouse, $actor) {
            $order = new Order;
            $order->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $warehouse['unit_id'], 'status' => 'draft',
                'number' => $this->numbers->next($company, 'order', $this->procurements->today($company)),
                'party_id' => $data['party_id'], 'warehouse_id' => $warehouse['id'], 'currency_code' => $this->procurements->currency($company),
                'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null, 'terms' => $data['terms'] ?? null,
                'quote_id' => $data['quote_id'] ?? null, 'project_id' => ($data['project_id'] ?? null) ?: null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ]);
            $order->total_minor = $this->total($data['lines']);
            $order->save();
            $this->writeLines($company, $order, $data['lines']);
            $this->audit->record('procurement.order_created', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /**
     * A draft changed (supplier, warehouse, dates, terms, lines).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $company, Order $order, int $baseVersion, array $data, User $actor): Order
    {
        $warehouse = $this->activeWarehouse($company, $data['warehouse_id'] ?? $order->warehouse_id);
        if (isset($data['party_id'])) {
            $this->lookups->supplier($company, $this->procurements->unit($warehouse['unit_id']), $data['party_id']);
        }
        if (isset($data['lines'])) {
            $this->checkLines($company, $data['lines']);
        }
        if (array_key_exists('project_id', $data)) {
            $this->checkProject($company, $data['project_id'], $order->project_id, $actor);
            $data['project_id'] = $data['project_id'] ?: null;
        }

        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $data, $warehouse, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['draft']);
            $order->fill([...array_intersect_key($data, array_flip(['party_id', 'order_date', 'expected_date', 'terms', 'project_id'])), 'warehouse_id' => $warehouse['id'], 'unit_id' => $warehouse['unit_id']]);
            if (isset($data['lines'])) {
                $this->procurements->query(OrderLine::class, $company)->where('order_id', $order->getKey())->delete();
                $this->writeLines($company, $order, $data['lines']);
                $order->total_minor = $this->total($data['lines']);
                // Lines written by hand are no longer the awarded quote.
                $order->quote_id = null;
            }
            $order->version++;
            $order->save();
            $this->audit->record('procurement.order_updated', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /** Checked against the unit's rules; approved at once within the limit, else waits for someone else. */
    public function submit(Organization $company, Order $order, int $baseVersion, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['draft']);
            $unit = $this->procurements->unit($order->unit_id);
            $this->lookups->supplier($company, $unit, $order->party_id, checkApproved: true);
            $this->checkQuotes($company, $unit, $order);
            if (Procurements::above($this->procurements->rule('po_approval_above', $unit), $order->total_minor, $order->currency_code)) {
                $order->forceFill(['status' => 'submitted', 'submitted_by' => $actor->getKey(), 'reject_reason' => null, 'version' => $order->version + 1])->save();
                $this->audit->record('procurement.order_submitted', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

                return $order;
            }
            $order->submitted_by = $actor->getKey();

            return $this->approved($company, $order, null, $actor);
        });
    }

    /** Approved by someone who neither wrote nor submitted it. */
    public function approve(Organization $company, Order $order, int $baseVersion, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['submitted']);
            if (in_array($actor->getKey(), [$order->created_by, $order->submitted_by], true)) {
                throw ProcurementException::ownRecord();
            }

            return $this->approved($company, $order, $actor, $actor);
        });
    }

    /** Sent back to the buyer as a draft, with the reason. */
    public function reject(Organization $company, Order $order, int $baseVersion, string $reason, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $reason, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['submitted']);
            if (in_array($actor->getKey(), [$order->created_by, $order->submitted_by], true)) {
                throw ProcurementException::ownRecord();
            }
            $order->forceFill(['status' => 'draft', 'reject_reason' => $reason, 'version' => $order->version + 1])->save();
            $this->audit->record('procurement.order_rejected', $order, new: [...$this->values($order), 'reason' => $reason], actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /** Given to the supplier. */
    public function send(Organization $company, Order $order, int $baseVersion, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['approved']);
            $order->forceFill(['status' => 'sent', 'sent_at' => now(), 'version' => $order->version + 1])->save();
            $this->audit->record('procurement.order_sent', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /** Not going ahead, while nothing has come in; an approved order frees its requisition lines. */
    public function cancel(Organization $company, Order $order, int $baseVersion, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['draft', 'submitted', 'approved', 'sent']);
            if (in_array($order->status, ['approved', 'sent'], true)) {
                $this->requisitions->ordered($company, $this->requisitionChanges($company, $order, -1));
            }
            $order->forceFill(['status' => 'cancelled', 'version' => $order->version + 1])->save();
            $this->audit->record('procurement.order_cancelled', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /** Part came in and the rest will not: closed. */
    public function close(Organization $company, Order $order, int $baseVersion, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $order, $baseVersion, $actor) {
            $order = $this->procurements->locked($company, $order, $baseVersion, ['partly_received']);
            $order->forceFill(['status' => 'closed', 'version' => $order->version + 1])->save();
            $this->audit->record('procurement.order_closed', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /** @return Collection<int, OrderLine> */
    public function linesOf(Organization $company, Order $order): Collection
    {
        return $this->procurements->query(OrderLine::class, $company)->where('order_id', $order->getKey())->orderBy('line_no')->get();
    }

    private function approved(Organization $company, Order $order, ?User $approver, User $actor): Order
    {
        $order->forceFill(['status' => 'approved', 'approved_by' => $approver?->getKey(), 'approved_at' => now(), 'reject_reason' => null,
            'version' => $order->version + 1])->save();
        $this->requisitions->ordered($company, $this->requisitionChanges($company, $order, 1));
        $this->audit->record('procurement.order_approved', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());
        PurchaseOrderApproved::dispatch($company->getKey(), $order->getKey());

        return $order;
    }

    /**
     * A big order needs quotes from enough suppliers: it must come from an
     * awarded request for quotation that had at least that many.
     */
    private function checkQuotes(Organization $company, Organization $unit, Order $order): void
    {
        $needed = (int) $this->procurements->rule('min_quotes', $unit);
        if ($needed <= 0) {
            return;
        }
        $threshold = $this->procurements->rule('min_quotes_above', $unit);
        if (is_array($threshold) && ! Procurements::above($threshold, $order->total_minor, $order->currency_code)) {
            return;
        }
        $have = 0;
        if ($order->quote_id !== null) {
            $rfq = $this->procurements->query(Quote::class, $company)->whereKey($order->quote_id)->value('rfq_id');
            $have = $rfq === null ? 0 : $this->procurements->query(Quote::class, $company)->where('rfq_id', $rfq)->count();
        }
        if ($have < $needed) {
            throw ProcurementException::quotesNeeded($needed, $have);
        }
    }

    /** @return array<string, int> Requisition line id => thousandths (times the sign). */
    private function requisitionChanges(Organization $company, Order $order, int $sign): array
    {
        $changes = [];
        foreach ($this->linesOf($company, $order) as $line) {
            if ($line->requisition_line_id !== null) {
                $changes[$line->requisition_line_id] = ($changes[$line->requisition_line_id] ?? 0) + $sign * $line->quantity_milli;
            }
        }

        return $changes;
    }

    /** @return array{id: string, unit_id: string, code: string, name: string, is_active: bool} */
    private function activeWarehouse(Organization $company, string $id): array
    {
        $warehouse = $this->lookups->warehouse($company, $id);
        if (! $warehouse['is_active']) {
            throw ValidationException::withMessages(['warehouse_id' => __('procurement::procurement.validation.warehouse_inactive')]);
        }

        return $warehouse;
    }

    /**
     * Items in use, and requisition lines of approved requisitions of the
     * company for the same item.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function checkLines(Organization $company, array $lines): void
    {
        $this->lookups->checkItems($company, $lines);
        $ids = array_values(array_filter(array_column($lines, 'requisition_line_id')));
        if ($ids === []) {
            return;
        }
        $found = $this->procurements->query(RequisitionLine::class, $company)->whereKey($ids)->get()->keyBy('id');
        $open = $this->procurements->query(Requisition::class, $company)->whereKey($found->pluck('requisition_id')->unique()->all())
            ->whereIn('status', ['approved', 'ordered'])->pluck('id')->all();
        $errors = [];
        foreach ($lines as $index => $line) {
            if (empty($line['requisition_line_id'])) {
                continue;
            }
            $source = $found[$line['requisition_line_id']] ?? null;
            if ($source === null || $source->item_id !== $line['item_id'] || ! in_array($source->requisition_id, $open, true)) {
                $errors["lines.{$index}.requisition_line_id"] = __('procurement::procurement.validation.requisition_line');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function total(array $lines): int
    {
        return array_sum(array_map(fn (array $line) => Procurements::value((int) $line['quantity_milli'], (int) $line['unit_price_minor']), $lines));
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(Organization $company, Order $order, array $lines): void
    {
        foreach (array_values($lines) as $index => $line) {
            (new OrderLine)->fill([
                'organization_id' => $company->getKey(), 'order_id' => $order->getKey(), 'line_no' => $index + 1, 'item_id' => $line['item_id'],
                'requisition_line_id' => $line['requisition_line_id'] ?? null, 'quantity_milli' => (int) $line['quantity_milli'],
                'unit_price_minor' => (int) $line['unit_price_minor'], 'received_milli' => 0, 'rejected_milli' => 0, 'note' => $line['note'] ?? null,
            ])->save();
        }
    }

    /** @return array<string, mixed> */
    /** PJ-7: an open project the person sees (Projects' contract); the one already on the order may stay. */
    private function checkProject(Organization $company, ?string $projectId, ?string $kept, User $actor): void
    {
        if ($projectId !== null && $projectId !== '' && $projectId !== $kept && ! app(ProjectLinks::class)->allows($company, $actor, $projectId)) {
            throw ValidationException::withMessages(['project_id' => __('procurement::procurement.validation.project')]);
        }
    }

    private function values(Order $order): array
    {
        return [...$order->only(['number', 'status', 'party_id', 'warehouse_id', 'total_minor', 'currency_code', 'quote_id']), 'order_date' => $order->order_date->toDateString()];
    }
}
