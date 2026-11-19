<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Events\OrderAmended;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\Amendment;

/**
 * A buyer's changes to an order: ship date, price, currency, PO number or
 * pieces, always with the reason, old and new values kept. Applied to the
 * factory order at once, or after someone else approves where rule
 * merchandising.amendment_approval says so (at the order's unit). The order
 * must not have changed since it was asked (its version). A new ship date
 * moves the TNA milestones not done yet.
 */
class Amendments
{
    /** What an amendment may change on the order. */
    private const FIELDS = ['ship_on', 'unit_price_minor', 'currency', 'po_number'];

    public function __construct(
        private Merchandise $merchandise,
        private BuyerOrders $orders,
        private TnaPlans $plans,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, Amendment> Newest first. */
    public function of(Organization $company, string $orderId): Collection
    {
        return $this->merchandise->query(Amendment::class, $company)->where('factory_order_id', $orderId)->orderByDesc('sequence')->get();
    }

    /**
     * @param  array<string, mixed>  $order  BuyerOrders::summary().
     * @param  array<string, mixed>  $data  Validated by AmendmentRequest.
     */
    public function request(Organization $company, array $order, array $data, User $actor): Amendment
    {
        if (! empty($data['op_id'])) {
            $done = $this->merchandise->query(Amendment::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($order['version'] !== (int) $data['base_version']) {
            throw MerchandisingException::versionConflict(['version' => $order['version'], 'status' => $order['status']]);
        }
        if (! in_array($order['status'], ['draft', 'confirmed'], true)) {
            throw MerchandisingException::wrongStatus($order['status']);
        }
        $changes = $this->changes($order, $data);
        if ($changes === []) {
            throw MerchandisingException::nothingChanged();
        }

        $amendment = $this->merchandise->transaction($company, function () use ($company, $order, $data, $changes, $actor) {
            $last = (int) $this->merchandise->query(Amendment::class, $company)->where('factory_order_id', $order['id'])
                ->orderByDesc('sequence')->lockForUpdate()->first()?->sequence;
            $amendment = new Amendment;
            $amendment->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $order['unit_id'], 'factory_order_id' => $order['id'], 'sequence' => $last + 1,
                'order_version' => $order['version'], 'changes' => $changes, 'reason' => $data['reason'], 'status' => 'pending',
                'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->audit->record('merchandising.amendment_requested', $amendment, new: ['order_id' => $order['id'], 'changes' => self::readable($changes)],
                reason: $data['reason'], actor: $actor, organizationId: $company->getKey());
            if ($this->merchandise->rule('amendment_approval', $this->merchandise->unit($order['unit_id'])) !== true) {
                $amendment = $this->applied($company, $amendment, $actor);
            }

            return $amendment;
        });
        if ($amendment->status === 'applied') {
            OrderAmended::dispatch($company->getKey(), $amendment->getKey(), $amendment->factory_order_id);
        }

        return $amendment;
    }

    /** Approved by someone other than who asked: applied to the order. */
    public function approve(Organization $company, Amendment $amendment, int $baseVersion, User $actor): Amendment
    {
        $amendment = $this->merchandise->transaction($company, function () use ($company, $amendment, $baseVersion, $actor) {
            $amendment = $this->notOwn($this->merchandise->locked($company, $amendment, $baseVersion, ['pending']), $actor);

            return $this->applied($company, $amendment, $actor);
        });
        OrderAmended::dispatch($company->getKey(), $amendment->getKey(), $amendment->factory_order_id);

        return $amendment;
    }

    public function reject(Organization $company, Amendment $amendment, int $baseVersion, string $reason, User $actor): Amendment
    {
        return $this->merchandise->transaction($company, function () use ($company, $amendment, $baseVersion, $reason, $actor) {
            $amendment = $this->notOwn($this->merchandise->locked($company, $amendment, $baseVersion, ['pending']), $actor);
            $amendment->forceFill(['status' => 'rejected', 'reject_reason' => $reason, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
                'version' => $amendment->version + 1])->save();
            $this->audit->record('merchandising.amendment_rejected', $amendment, new: ['order_id' => $amendment->factory_order_id], reason: $reason,
                actor: $actor, organizationId: $company->getKey());

            return $amendment;
        });
    }

    /** The new values written to the factory order (at the version asked), then the TNA moved. */
    private function applied(Organization $company, Amendment $amendment, User $actor): Amendment
    {
        $set = [];
        foreach ($amendment->changes as $field => $change) {
            $set[$field] = $field === 'lines' ? $change['set'] : $change['new'];
        }
        $order = $this->orders->amend($company, $amendment->factory_order_id, $amendment->order_version, $set, $actor);
        $amendment->forceFill(['status' => 'applied', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'version' => $amendment->version + 1])->save();
        $this->audit->record('merchandising.amendment_applied', $amendment, new: ['order_id' => $order['id'], 'changes' => self::readable($amendment->changes)],
            actor: $actor, organizationId: $company->getKey());
        $plan = $this->plans->of($company, $order['id']);
        if (isset($amendment->changes['ship_on']) && $plan !== null) {
            $this->plans->shift($company, $plan, $order['ship_on'], null, $actor);
        }

        return $amendment;
    }

    /**
     * Each given field that differs from the order now, old and new; pieces
     * as totals plus the new lines to set.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private function changes(array $order, array $data): array
    {
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== $order[$field]) {
                $changes[$field] = ['old' => $order[$field], 'new' => $data[$field]];
            }
        }
        if (isset($data['lines'])) {
            $lines = array_values(array_filter($data['lines'], fn (array $line) => (int) $line['quantity'] > 0));
            $changes['lines'] = ['old' => $order['pieces'], 'new' => (int) array_sum(array_column($lines, 'quantity')), 'set' => $lines];
        }

        return $changes;
    }

    private function notOwn(Amendment $amendment, User $actor): Amendment
    {
        if ($amendment->requested_by === $actor->getKey()) {
            throw MerchandisingException::ownRecord();
        }

        return $amendment;
    }

    /**
     * @param  array<string, array<string, mixed>>  $changes
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function readable(array $changes): array
    {
        return array_map(fn (array $change) => ['old' => $change['old'], 'new' => $change['new']], $changes);
    }
}
