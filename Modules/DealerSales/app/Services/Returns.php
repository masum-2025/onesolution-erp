<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\DealerSales\Events\DealerGoodsReturned;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\ReturnLine;
use Modules\DealerSales\Models\SalesReturn;
use Modules\Inventory\Services\Stock;

/**
 * Goods a dealer sends back (return) or claims as damaged (damage), against
 * one delivery, within rule dealer_sales.return_window_days of it and never
 * more of a line than was delivered less what is already claimed (waiting or
 * approved). Approved by someone other than the one who asked: a return
 * comes back into the delivery's warehouse at what it cost (cost of sales
 * reversed); damaged goods do not come back. Both give the dealer a draft
 * credit note in Accounting (income on dealer_sales.returns) at the
 * delivered price. Sent back with a reason: nothing happens.
 */
class Returns
{
    public const STEPS = ['approve', 'reject'];

    public const RETURNS_KEY = 'dealer_sales.returns';

    public function __construct(
        private SalesBooks $books,
        private Numbers $numbers,
        private Deliveries $deliveries,
        private Stock $stock,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds
     * @param  array<string, mixed>  $filters
     * @return Builder<SalesReturn>
     */
    public function list(Organization $company, array $unitIds, ?array $dealerIds, array $filters): Builder
    {
        return $this->books->query(SalesReturn::class, $company)->whereIn('unit_id', $unitIds)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds === [] ? ['-'] : $dealerIds))
            ->when($filters['dealer_id'] ?? null, fn ($query, $id) => $query->where('dealer_id', $id))
            ->when($filters['delivery_id'] ?? null, fn ($query, $id) => $query->where('delivery_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->orderByDesc('created_at')->orderByDesc('number');
    }

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds
     */
    public function find(Organization $company, array $unitIds, ?array $dealerIds, string $id): SalesReturn
    {
        return $this->list($company, $unitIds, $dealerIds, [])->whereKey($id)->first() ?? throw DealerSalesException::notFound('return');
    }

    /**
     * @param  list<string>  $returnIds
     * @return Collection<int, ReturnLine>
     */
    public function lines(Organization $company, array $returnIds): Collection
    {
        return $returnIds === [] ? collect() : $this->books->query(ReturnLine::class, $company)->whereIn('return_id', $returnIds)->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Quantity of each delivery line already claimed (waiting or approved).
     *
     * @return array<string, int>
     */
    public function claimed(Organization $company, string $deliveryId): array
    {
        $returns = $this->books->query(SalesReturn::class, $company)->where('delivery_id', $deliveryId)->whereIn('status', ['pending', 'approved'])->pluck('id')->all();

        return $this->lines($company, array_map('strval', $returns))->groupBy('delivery_line_id')
            ->map(fn (Collection $rows) => (int) $rows->sum('quantity_milli'))->all();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by ReturnRequest.
     */
    public function request(Organization $company, Delivery $delivery, array $data, User $actor): SalesReturn
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(SalesReturn::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $unit = $this->books->unit($delivery->unit_id);
        $window = (int) $this->books->rule('return_window_days', $unit);
        if ($delivery->delivered_on->diffInDays($this->books->today($company)) > $window) {
            throw DealerSalesException::returnWindowClosed($window);
        }

        return $this->books->transaction($company, function () use ($company, $delivery, $data, $actor, $unit) {
            // One claim at a time per delivery, so two can never take the same goods.
            $this->books->query(Delivery::class, $company)->whereKey($delivery->getKey())->lockForUpdate()->first();
            $delivered = $this->deliveries->lines($company, [(string) $delivery->getKey()])->keyBy(fn (DeliveryLine $line) => (string) $line->getKey());
            $claimed = $this->claimed($company, (string) $delivery->getKey());
            $rows = [];
            foreach ($data['lines'] as $row) {
                $line = $delivered[$row['delivery_line_id']] ?? throw DealerSalesException::notFound('delivery_line');
                $left = $line->quantity_milli - ($claimed[$row['delivery_line_id']] ?? 0);
                if ((int) $row['quantity_milli'] > $left) {
                    throw DealerSalesException::overReturn($line->item_id, max(0, $left));
                }
                $rows[] = ['delivery_line_id' => $row['delivery_line_id'], 'item_id' => $line->item_id, 'quantity_milli' => (int) $row['quantity_milli'],
                    'unit_price_minor' => $line->unit_price_minor, 'amount_minor' => Orders::amount((int) $row['quantity_milli'], $line->unit_price_minor)];
            }
            $return = new SalesReturn([
                'organization_id' => $company->getKey(), 'unit_id' => $delivery->unit_id, 'number' => $this->numbers->next($company, $unit, 'return'),
                'dealer_id' => $delivery->dealer_id, 'delivery_id' => $delivery->getKey(), 'kind' => $data['kind'], 'status' => 'pending',
                'reason' => $data['reason'], 'currency' => $delivery->currency, 'value_minor' => array_sum(array_column($rows, 'amount_minor')),
                'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $return->save();
            foreach ($rows as $row) {
                (new ReturnLine(['organization_id' => $company->getKey(), 'return_id' => $return->getKey(), ...$row]))->save();
            }
            $this->audit->record('dealer_sales.return_requested', $return, new: [...$this->values($return), 'lines' => $rows], actor: $actor, organizationId: $company->getKey());

            return $return;
        });
    }

    /**
     * @param  array{id: string, name: string, crm_contact_id: ?string}  $dealer
     */
    public function decide(Organization $company, SalesReturn $return, array $dealer, string $step, int $baseVersion, ?string $note, User $actor): SalesReturn
    {
        if ($step === 'reject' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['reason' => __('dealer_sales::dealer_sales.validation.reason_needed')]);
        }

        $done = $this->books->transaction($company, function () use ($company, $return, $dealer, $step, $baseVersion, $note, $actor) {
            $return = $this->books->locked($company, $return, $baseVersion, ['pending']);
            if ($step === 'approve' && $return->requested_by === $actor->getKey()) {
                throw DealerSalesException::ownApproval();
            }
            $old = $this->values($return);
            $return->fill(['status' => $step === 'approve' ? 'approved' : 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note]);
            if ($step === 'approve') {
                $this->settle($company, $return, $dealer, $actor);
            }
            $return->version++;
            $return->save();
            $this->audit->record("dealer_sales.return_{$step}", $return, old: $old, new: $this->values($return), actor: $actor, organizationId: $company->getKey());

            return $return;
        });
        if ($done->status === 'approved') {
            DealerGoodsReturned::dispatch((string) $company->getKey(), $done->dealer_id, (string) $done->getKey());
        }

        return $done;
    }

    /** Goods back into stock (a return) at what they cost, cost of sales reversed, and the dealer's credit note. */
    private function settle(Organization $company, SalesReturn $return, array $dealer, User $actor): void
    {
        $delivery = $this->books->query(Delivery::class, $company)->whereKey($return->delivery_id)->firstOrFail();
        $lines = $this->lines($company, [(string) $return->getKey()]);
        $delivered = $this->deliveries->lines($company, [(string) $delivery->getKey()])->keyBy(fn (DeliveryLine $line) => (string) $line->getKey());
        $books = $this->customers->available($company);
        if ($return->kind === 'return') {
            $moved = $this->stock->take($company, $delivery->warehouse_id, $lines->map(function (ReturnLine $line) use ($delivered) {
                $out = $delivered[$line->delivery_line_id];

                return ['item_id' => $line->item_id, 'quantity_milli' => -$line->quantity_milli,
                    'value_minor' => $out->quantity_milli === 0 ? 0 : intdiv($out->cost_minor * $line->quantity_milli, $out->quantity_milli)];
            })->values()->all(), ['module' => 'dealer_sales', 'type' => 'return', 'id' => (string) $return->getKey(), 'actor_id' => $actor->getKey()], $this->books->today($company));
            $return->cost_minor = abs((int) $moved['cost_minor']);
            if ($books && $return->cost_minor > 0) {
                $return->journal_id = $this->deliveries->costOfSales($company, $return, $delivery, $return->cost_minor, true);
            }
        }
        if ($books && ($dealer['crm_contact_id'] ?? null) !== null) {
            $items = collect($this->stock->items($company, $lines->pluck('item_id')->unique()->values()->all(), null, max(1, $lines->count())))->keyBy('id');
            $party = $this->customers->forContact($company, $dealer['crm_contact_id'], ['name' => $dealer['name']], $actor);
            $return->credit_note_id = $this->customers->draftCreditNote($company, [
                'party_id' => $party, 'issue_date' => $this->books->today($company)->toDateString(), 'reference' => "{$return->number} {$delivery->number}",
                'notes' => __("dealer_sales::dealer_sales.credit_note_{$return->kind}", ['return' => $return->number, 'delivery' => $delivery->number]),
                'income_key' => self::RETURNS_KEY,
                'lines' => $lines->map(fn (ReturnLine $line) => [
                    'description' => trim(($items[$line->item_id]['sku'] ?? '').' '.($items[$line->item_id]['name'] ?? '')),
                    'quantity_milli' => $line->quantity_milli, 'unit_price_minor' => $line->unit_price_minor,
                ])->values()->all(),
            ], $actor)['id'];
        }
    }

    /** @return array<string, mixed> */
    private function values(SalesReturn $return): array
    {
        return $return->only(['number', 'dealer_id', 'delivery_id', 'kind', 'status', 'reason', 'currency', 'value_minor', 'cost_minor', 'credit_note_id', 'decision_note']);
    }
}
