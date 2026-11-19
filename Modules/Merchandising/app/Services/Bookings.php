<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Events\MaterialsBooked;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\Booking;
use Modules\Procurement\Services\PurchaseRequests;

/**
 * An order's materials booked: what its style's bill of materials needs
 * for all its pieces, asked for as one requisition through Procurement's
 * public PurchaseRequests (when the company has Procurement on). Once per
 * order; asking again returns the same booking. Procurement's own rules
 * (approval, quotes) follow from there.
 */
class Bookings
{
    public function __construct(
        private Merchandise $merchandise,
        private BuyerOrders $orders,
        private PurchaseRequests $purchases,
        private AuditLogger $audit,
    ) {}

    public function available(Organization $company): bool
    {
        return $this->purchases->available($company);
    }

    public function of(Organization $company, string $orderId): ?Booking
    {
        return $this->merchandise->query(Booking::class, $company)->where('factory_order_id', $orderId)->first();
    }

    /**
     * Where the requisition stands (Procurement's summary), or null.
     *
     * @return array<string, mixed>|null
     */
    public function status(Organization $company, Booking $booking): ?array
    {
        return $this->available($company) ? $this->purchases->status($company, $booking->requisition_id) : null;
    }

    /**
     * @param  array<string, mixed>  $order  BuyerOrders::summary().
     */
    public function book(Organization $company, array $order, ?string $neededBy, User $actor): Booking
    {
        $existing = $this->of($company, $order['id']);
        if ($existing !== null) {
            return $existing;
        }
        if (! $this->available($company)) {
            throw MerchandisingException::procurementOff();
        }
        if (in_array($order['status'], ['shipped', 'cancelled'], true)) {
            throw MerchandisingException::wrongStatus($order['status']);
        }
        $needs = $this->orders->needs($company, $order['id']);
        if ($needs === []) {
            throw MerchandisingException::noMaterials();
        }
        $lines = array_map(fn (string $item, int $milli) => ['item_id' => $item, 'quantity_milli' => $milli], array_keys($needs), array_values($needs));

        $booking = $this->merchandise->transaction($company, function () use ($company, $order, $neededBy, $lines, $actor) {
            $requisitionId = $this->purchases->raise($company, ['module' => 'merchandising', 'type' => 'order', 'id' => $order['id']], $lines, $actor,
                $this->merchandise->unit($order['unit_id']), $neededBy, __('merchandising::merchandising.booking_purpose', ['number' => $order['number']]));
            $booking = new Booking;
            $booking->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $order['unit_id'], 'factory_order_id' => $order['id'],
                'requisition_id' => $requisitionId, 'booked_by' => $actor->getKey(),
            ])->save();
            $this->audit->record('merchandising.materials_booked', $booking, new: ['order_id' => $order['id'], 'requisition_id' => $requisitionId, 'items' => count($lines)],
                actor: $actor, organizationId: $company->getKey());

            return $booking;
        });
        MaterialsBooked::dispatch($company->getKey(), $order['id'], $booking->requisition_id);

        return $booking;
    }
}
