<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\Quote;
use Modules\Procurement\Models\QuoteLine;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\Rfq;
use Modules\Procurement\Models\RfqLine;
use Modules\Procurement\Models\SupplierProfile;

/**
 * Requests for quotation: the items (from an approved requisition's open
 * lines, or written), suppliers' quotes with a price per line, a side by
 * side comparison, and the award: the chosen quote becomes a draft
 * purchase order at its prices.
 */
class Rfqs
{
    public function __construct(
        private Procurements $procurements,
        private Lookups $lookups,
        private Numbers $numbers,
        private Requisitions $requisitions,
        private Orders $orders,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated by RfqRequest.
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Rfq
    {
        $requisition = null;
        if (! empty($data['requisition_id'])) {
            $requisition = $this->procurements->query(Requisition::class, $company)->whereKey($data['requisition_id'])
                ->whereIn('unit_id', $this->procurements->subtreeIds($unit))->first() ?? throw ProcurementException::notFound('requisition');
            if ($requisition->status !== 'approved') {
                throw ProcurementException::wrongStatus($requisition->status);
            }
        }
        $lines = $data['lines'] ?? null;
        if ($lines === null && $requisition !== null) {
            $lines = $this->requisitions->linesOf($company, $requisition)->filter(fn ($line) => $line->ordered_milli < $line->quantity_milli)
                ->map(fn ($line) => ['item_id' => $line->item_id, 'quantity_milli' => $line->quantity_milli - $line->ordered_milli, 'requisition_line_id' => $line->getKey()])
                ->values()->all();
        }
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => __('procurement::procurement.validation.lines')]);
        }
        $this->lookups->checkItems($company, $lines);

        return $this->procurements->transaction($company, function () use ($company, $unit, $data, $requisition, $lines, $actor) {
            $rfq = new Rfq;
            $rfq->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $requisition?->unit_id ?? $unit->getKey(), 'status' => 'open',
                'number' => $this->numbers->next($company, 'rfq', $this->procurements->today($company)),
                'requisition_id' => $requisition?->getKey(), 'due_date' => $data['due_date'] ?? null, 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(), 'version' => 1,
            ])->save();
            foreach (array_values($lines) as $index => $line) {
                (new RfqLine)->fill([
                    'organization_id' => $company->getKey(), 'rfq_id' => $rfq->getKey(), 'line_no' => $index + 1, 'item_id' => $line['item_id'],
                    'requisition_line_id' => $line['requisition_line_id'] ?? null, 'quantity_milli' => (int) $line['quantity_milli'],
                ])->save();
            }
            $this->audit->record('procurement.rfq_created', $rfq, new: $this->values($rfq), actor: $actor, organizationId: $company->getKey());

            return $rfq;
        });
    }

    /**
     * The due date and note of an open request changed.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $company, Rfq $rfq, int $baseVersion, array $data, User $actor): Rfq
    {
        return $this->procurements->transaction($company, function () use ($company, $rfq, $baseVersion, $data, $actor) {
            $rfq = $this->procurements->locked($company, $rfq, $baseVersion, ['open']);
            $rfq->fill(array_intersect_key($data, array_flip(['due_date', 'note'])));
            $rfq->version++;
            $rfq->save();
            $this->audit->record('procurement.rfq_updated', $rfq, new: $this->values($rfq), actor: $actor, organizationId: $company->getKey());

            return $rfq;
        });
    }

    /**
     * A supplier's quote: a price for every line. Saving again for the same
     * supplier replaces their quote.
     *
     * @param  array<string, mixed>  $data  Validated by QuoteRequest.
     */
    public function saveQuote(Organization $company, Rfq $rfq, int $baseVersion, array $data, User $actor): Quote
    {
        $this->lookups->supplier($company, $this->procurements->unit($rfq->unit_id), $data['party_id']);

        return $this->procurements->transaction($company, function () use ($company, $rfq, $baseVersion, $data, $actor) {
            $rfq = $this->procurements->locked($company, $rfq, $baseVersion, ['open']);
            $lines = $this->linesOf($company, $rfq);
            $prices = $data['prices'];
            $errors = [];
            foreach ($lines as $line) {
                if (! array_key_exists($line->getKey(), $prices)) {
                    $errors["prices.{$line->getKey()}"] = __('procurement::procurement.validation.price');
                }
            }
            foreach (array_keys($prices) as $id) {
                if (! $lines->contains(fn (RfqLine $line) => $line->getKey() === $id)) {
                    $errors["prices.{$id}"] = __('procurement::procurement.validation.price_line');
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $quote = $this->procurements->query(Quote::class, $company)->where('rfq_id', $rfq->getKey())->where('party_id', $data['party_id'])->first() ?? new Quote;
            $quote->fill([
                'organization_id' => $company->getKey(), 'rfq_id' => $rfq->getKey(), 'party_id' => $data['party_id'],
                'reference' => $data['reference'] ?? null, 'valid_until' => $data['valid_until'] ?? null, 'lead_days' => $data['lead_days'] ?? null,
                'total_minor' => $lines->sum(fn (RfqLine $line) => Procurements::value($line->quantity_milli, (int) $prices[$line->getKey()])),
                'created_by' => $quote->created_by ?? $actor->getKey(),
            ])->save();
            $this->procurements->query(QuoteLine::class, $company)->where('quote_id', $quote->getKey())->delete();
            foreach ($lines as $line) {
                (new QuoteLine)->fill(['organization_id' => $company->getKey(), 'quote_id' => $quote->getKey(), 'rfq_line_id' => $line->getKey(),
                    'unit_price_minor' => (int) $prices[$line->getKey()]])->save();
            }
            $rfq->forceFill(['version' => $rfq->version + 1])->save();
            $this->audit->record('procurement.quote_saved', $rfq, new: ['quote_id' => $quote->getKey(), 'party_id' => $quote->party_id, 'total_minor' => $quote->total_minor],
                actor: $actor, organizationId: $company->getKey());

            return $quote;
        });
    }

    /**
     * Quotes side by side: per line each supplier's price and the lowest;
     * per quote its total, lead time, validity and whether the supplier is
     * on the approved list.
     *
     * @return array{lines: list<array<string, mixed>>, quotes: list<array<string, mixed>>, lowest_quote_id: string|null}
     */
    public function compare(Organization $company, Rfq $rfq): array
    {
        $lines = $this->linesOf($company, $rfq);
        $quotes = $this->quotesOf($company, $rfq);
        $prices = $this->procurements->query(QuoteLine::class, $company)->whereIn('quote_id', $quotes->pluck('id')->all())->get()
            ->groupBy('rfq_line_id')->map(fn ($rows) => $rows->pluck('unit_price_minor', 'quote_id')->all());
        $items = $this->lookups->items($company, $lines->pluck('item_id')->all());
        $vendors = $this->lookups->vendors($company, $quotes->pluck('party_id')->all());
        $approved = $this->procurements->query(SupplierProfile::class, $company)->whereIn('party_id', $quotes->pluck('party_id')->all())->where('approved', true)->pluck('party_id')->all();

        return [
            'lines' => $lines->map(function (RfqLine $line) use ($prices, $items) {
                $row = $prices[$line->getKey()] ?? [];

                return [
                    'id' => $line->getKey(), 'item_id' => $line->item_id, 'item' => $items[$line->item_id]['name'] ?? null, 'sku' => $items[$line->item_id]['sku'] ?? null,
                    'quantity_milli' => $line->quantity_milli, 'prices' => $row, 'lowest_quote_id' => $row === [] ? null : array_keys($row, min($row), true)[0],
                ];
            })->values()->all(),
            'quotes' => $quotes->map(fn (Quote $quote) => [
                'id' => $quote->getKey(), 'party_id' => $quote->party_id, 'supplier' => $vendors[$quote->party_id]['name'] ?? null,
                'approved_supplier' => in_array($quote->party_id, $approved, true), 'reference' => $quote->reference,
                'valid_until' => $quote->valid_until?->toDateString(), 'lead_days' => $quote->lead_days, 'total_minor' => $quote->total_minor, 'chosen' => $quote->chosen,
            ])->values()->all(),
            'lowest_quote_id' => $quotes->sortBy('total_minor')->first()?->getKey(),
        ];
    }

    /**
     * The chosen quote becomes a draft purchase order (the buyer checks and
     * submits it); the request is awarded.
     *
     * @param  array{quote_id: string, warehouse_id: string, order_date: string, expected_date?: string|null, terms?: string|null}  $data
     */
    public function award(Organization $company, Rfq $rfq, int $baseVersion, array $data, User $actor): Order
    {
        return $this->procurements->transaction($company, function () use ($company, $rfq, $baseVersion, $data, $actor) {
            $rfq = $this->procurements->locked($company, $rfq, $baseVersion, ['open']);
            $quote = $this->procurements->query(Quote::class, $company)->where('rfq_id', $rfq->getKey())->whereKey($data['quote_id'])->first()
                ?? throw ProcurementException::notFound('quote');
            $prices = $this->procurements->query(QuoteLine::class, $company)->where('quote_id', $quote->getKey())->pluck('unit_price_minor', 'rfq_line_id');
            $expected = $data['expected_date'] ?? ($quote->lead_days !== null
                ? CarbonImmutable::parse($data['order_date'])->addDays($quote->lead_days)->toDateString() : null);

            $order = $this->orders->create($company, [
                'party_id' => $quote->party_id, 'warehouse_id' => $data['warehouse_id'], 'order_date' => $data['order_date'],
                'expected_date' => $expected, 'terms' => $data['terms'] ?? null, 'quote_id' => $quote->getKey(),
                'lines' => $this->linesOf($company, $rfq)->map(fn (RfqLine $line) => [
                    'item_id' => $line->item_id, 'quantity_milli' => $line->quantity_milli, 'unit_price_minor' => (int) $prices[$line->getKey()],
                    'requisition_line_id' => $line->requisition_line_id,
                ])->values()->all(),
            ], $actor);
            $quote->forceFill(['chosen' => true])->save();
            $rfq->forceFill(['status' => 'awarded', 'version' => $rfq->version + 1])->save();
            $this->audit->record('procurement.rfq_awarded', $rfq, new: [...$this->values($rfq), 'quote_id' => $quote->getKey(), 'order_id' => $order->getKey()], actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    public function cancel(Organization $company, Rfq $rfq, int $baseVersion, User $actor): Rfq
    {
        return $this->procurements->transaction($company, function () use ($company, $rfq, $baseVersion, $actor) {
            $rfq = $this->procurements->locked($company, $rfq, $baseVersion, ['open']);
            $rfq->forceFill(['status' => 'cancelled', 'version' => $rfq->version + 1])->save();
            $this->audit->record('procurement.rfq_cancelled', $rfq, new: $this->values($rfq), actor: $actor, organizationId: $company->getKey());

            return $rfq;
        });
    }

    /** @return Collection<int, RfqLine> */
    public function linesOf(Organization $company, Rfq $rfq): Collection
    {
        return $this->procurements->query(RfqLine::class, $company)->where('rfq_id', $rfq->getKey())->orderBy('line_no')->get();
    }

    /** @return Collection<int, Quote> */
    public function quotesOf(Organization $company, Rfq $rfq): Collection
    {
        return $this->procurements->query(Quote::class, $company)->where('rfq_id', $rfq->getKey())->orderBy('total_minor')->get();
    }

    /** @return array<string, mixed> */
    private function values(Rfq $rfq): array
    {
        return [...$rfq->only(['number', 'status', 'unit_id', 'requisition_id']), 'due_date' => $rfq->due_date?->toDateString()];
    }
}
