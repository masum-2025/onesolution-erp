<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Modules\Accounting\Services\Bills;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Models\SupplierProfile;

/**
 * Suppliers are Accounting's vendors. Procurement keeps, per vendor, whether
 * it is on the approved supplier list (changed only by an approver, audited),
 * its categories and notes, and how it has delivered: on time (the last
 * delivery of an order by its expected date) and rejected (share of what
 * came in).
 */
class Suppliers
{
    public function __construct(private Procurements $procurements, private Bills $bills, private AuditLogger $audit) {}

    /** @return list<array<string, mixed>> */
    public function list(Organization $company, ?string $search = null): array
    {
        $vendors = $this->bills->vendors($company, null, $search);
        $ids = array_column($vendors, 'id');
        $profiles = $this->procurements->query(SupplierProfile::class, $company)->whereIn('party_id', $ids)->get()->keyBy('party_id');
        $stats = $this->stats($company, $ids);

        return array_map(fn (array $vendor) => $this->shape($vendor, $profiles[$vendor['id']] ?? null, $stats[$vendor['id']] ?? null), $vendors);
    }

    /** @return array<string, mixed> */
    public function one(Organization $company, string $partyId): array
    {
        $vendor = $this->bills->vendors($company, [$partyId])[0] ?? throw ProcurementException::notFound('supplier');
        $profile = $this->procurements->query(SupplierProfile::class, $company)->where('party_id', $partyId)->first();

        return $this->shape($vendor, $profile, $this->stats($company, [$partyId])[$partyId] ?? null);
    }

    /**
     * Categories and notes; the approved flag only for an approver.
     *
     * @param  array{approved?: bool, categories?: list<string>|null, notes?: string|null, base_version?: int|null}  $data
     */
    public function saveProfile(Organization $company, string $partyId, array $data, bool $mayApprove, User $actor): array
    {
        $this->bills->vendors($company, [$partyId])[0] ?? throw ProcurementException::notFound('supplier');
        if (array_key_exists('approved', $data) && ! $mayApprove) {
            throw ProcurementException::ownRecord();
        }

        $this->procurements->transaction($company, function () use ($company, $partyId, $data, $actor) {
            $profile = $this->procurements->query(SupplierProfile::class, $company)->where('party_id', $partyId)->lockForUpdate()->first();
            if ($profile !== null && isset($data['base_version']) && $profile->version !== (int) $data['base_version']) {
                throw ProcurementException::versionConflict(['version' => $profile->version]);
            }
            $old = $profile?->only(['approved', 'categories', 'notes']) ?? [];
            $profile ??= (new SupplierProfile)->fill(['organization_id' => $company->getKey(), 'party_id' => $partyId, 'approved' => false, 'version' => 0]);
            $profile->fill(array_intersect_key($data, array_flip(['categories', 'notes'])));
            if (array_key_exists('approved', $data) && (bool) $data['approved'] !== (bool) $profile->approved) {
                $profile->approved = (bool) $data['approved'];
                $profile->approved_by = $profile->approved ? $actor->getKey() : null;
            }
            $profile->version++;
            $profile->save();
            $this->audit->record('procurement.supplier_profile_saved', $profile, old: $old, new: $profile->only(['party_id', 'approved', 'categories', 'notes']),
                actor: $actor, organizationId: $company->getKey());
        });

        return $this->one($company, $partyId);
    }

    /**
     * Per vendor: orders, on-time percent of finished deliveries and rejected percent of what came in.
     *
     * @param  list<string>  $partyIds
     * @return array<string, array{orders: int, on_time_percent: int|null, rejected_percent: int|null}>
     */
    private function stats(Organization $company, array $partyIds): array
    {
        if ($partyIds === []) {
            return [];
        }
        $orders = $this->procurements->query(Order::class, $company)->whereIn('party_id', $partyIds)->whereNotIn('status', ['draft', 'submitted', 'cancelled'])->get();
        $lastDelivery = $this->procurements->query(Receipt::class, $company)->whereIn('order_id', $orders->pluck('id')->all())
            ->get()->groupBy('order_id')->map(fn ($receipts) => $receipts->max(fn (Receipt $receipt) => $receipt->received_on->toDateString()));
        $lines = $this->procurements->query(OrderLine::class, $company)->whereIn('order_id', $orders->pluck('id')->all())->get()->groupBy('order_id');

        $result = [];
        foreach ($orders->groupBy('party_id') as $party => $partyOrders) {
            $finished = $partyOrders->filter(fn (Order $order) => in_array($order->status, ['received', 'closed'], true) && $order->expected_date !== null && isset($lastDelivery[$order->getKey()]));
            $onTime = $finished->filter(fn (Order $order) => $lastDelivery[$order->getKey()] <= $order->expected_date->toDateString())->count();
            $received = $partyOrders->sum(fn (Order $order) => ($lines[$order->getKey()] ?? collect())->sum('received_milli'));
            $rejected = $partyOrders->sum(fn (Order $order) => ($lines[$order->getKey()] ?? collect())->sum('rejected_milli'));
            $result[$party] = [
                'orders' => $partyOrders->count(),
                'on_time_percent' => $finished->isEmpty() ? null : intdiv($onTime * 100, $finished->count()),
                'rejected_percent' => $received + $rejected === 0 ? null : intdiv($rejected * 100, $received + $rejected),
            ];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function shape(array $vendor, ?SupplierProfile $profile, ?array $stats): array
    {
        return [
            ...$vendor,
            'approved' => (bool) $profile?->approved,
            'categories' => $profile?->categories ?? [],
            'notes' => $profile?->notes,
            'profile_version' => $profile?->version,
            'orders' => $stats['orders'] ?? 0,
            'on_time_percent' => $stats['on_time_percent'] ?? null,
            'rejected_percent' => $stats['rejected_percent'] ?? null,
        ];
    }
}
