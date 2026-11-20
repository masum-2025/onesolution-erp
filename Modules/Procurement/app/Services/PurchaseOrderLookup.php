<?php

namespace Modules\Procurement\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Procurement\Models\Order;

/**
 * Public read-only service: purchase orders for other modules (Factory ERP's
 * back-to-back L/Cs pay for them). Only orders that were approved and not
 * cancelled; nothing when Procurement is off at the company.
 *
 *     $orders = app(PurchaseOrderLookup::class)->find($company, $ids);
 */
class PurchaseOrderLookup
{
    /** Orders that are, or were, real commitments to a supplier. */
    private const COMMITTED = ['approved', 'sent', 'partly_received', 'received', 'closed'];

    public function __construct(private Procurements $procurements, private ModuleResolver $modules) {}

    public function available(Organization $company): bool
    {
        return $this->modules->isEnabled('procurement', $company);
    }

    /**
     * The company's committed orders among the ids, keyed by id.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, number: string, status: string, party_id: string, unit_id: string, currency: string, total_minor: int, order_date: string|null}>
     */
    public function find(Organization $company, array $ids): array
    {
        if ($ids === [] || ! $this->available($company)) {
            return [];
        }

        return $this->procurements->query(Order::class, $company)->whereKey($ids)->whereIn('status', self::COMMITTED)->get()
            ->mapWithKeys(fn (Order $order) => [$order->getKey() => $this->row($order)])->all();
    }

    /**
     * Committed orders at the units, of one supplier when given, newest first; a number to search for.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function committed(Organization $company, array $unitIds, ?string $partyId = null, ?string $search = null, int $limit = 50): array
    {
        if (! $this->available($company)) {
            return [];
        }
        $query = $this->procurements->query(Order::class, $company)->whereIn('unit_id', $unitIds)->whereIn('status', self::COMMITTED)
            ->when($partyId, fn ($query) => $query->where('party_id', $partyId))->orderByDesc('order_date')->limit($limit);
        if ($search !== null && trim($search) !== '') {
            $query->where('number', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%');
        }

        return $query->get()->map(fn (Order $order) => $this->row($order))->values()->all();
    }

    /** @return array{id: string, number: string, status: string, party_id: string, unit_id: string, currency: string, total_minor: int, order_date: string|null} */
    private function row(Order $order): array
    {
        return [
            'id' => $order->getKey(), 'number' => (string) $order->number, 'status' => $order->status, 'party_id' => $order->party_id, 'unit_id' => $order->unit_id,
            'currency' => $order->currency_code, 'total_minor' => (int) $order->total_minor, 'order_date' => $order->order_date?->toDateString(),
        ];
    }
}
