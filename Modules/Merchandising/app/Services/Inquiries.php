<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\Inquiry;

/**
 * Buyers' inquiries: what a buyer (a CRM organization tagged "buyer", the
 * same list the factory uses) asked for, priced in quotations, then won,
 * lost (with the reason) or cancelled. The style, when known, is the
 * buyer's own style in the factory. Every change is audited; an op id
 * makes writing one safe to retry.
 */
class Inquiries
{
    /** CRM's tag for a buyer (the factory's styles and orders use the same). */
    public const BUYER_TAG = 'buyer';

    public function __construct(
        private Merchandise $merchandise,
        private Numbers $numbers,
        private Organizations $buyers,
        private BuyerOrders $orders,
        private AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $data  Validated by InquiryRequest. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Inquiry
    {
        if (! empty($data['op_id'])) {
            $existing = $this->merchandise->query(Inquiry::class, $company)->where('op_id', $data['op_id'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        if (! $this->buyers->has($company, $data['buyer_id'], self::BUYER_TAG)) {
            throw MerchandisingException::notABuyer();
        }
        $this->checkStyle($company, $data['buyer_id'], $data['style_id'] ?? null);
        $this->checkMerchandiser($company, $data['merchandiser_id'] ?? null);

        return $this->merchandise->transaction($company, function () use ($company, $unit, $data, $actor) {
            $today = $this->merchandise->today($company);
            $inquiry = new Inquiry;
            $inquiry->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'status' => 'open',
                'number' => $this->numbers->next($company, 'inquiry', $today),
                'buyer_id' => $data['buyer_id'], 'style_id' => $data['style_id'] ?? null, 'title' => $data['title'], 'season' => $data['season'] ?? null,
                'quantity' => (int) $data['quantity'], 'currency_code' => $data['currency_code'] ?? $this->merchandise->currency($company),
                'target_price_minor' => $data['target_price_minor'] ?? null, 'target_ship_on' => $data['target_ship_on'] ?? null,
                'received_on' => $data['received_on'] ?? $today->toDateString(), 'merchandiser_id' => $data['merchandiser_id'] ?? $actor->getKey(),
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->audit->record('merchandising.inquiry_created', $inquiry, new: $this->values($inquiry), actor: $actor, organizationId: $company->getKey());

            return $inquiry;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, Inquiry $inquiry, int $baseVersion, array $data, User $actor): Inquiry
    {
        if (array_key_exists('style_id', $data)) {
            $this->checkStyle($company, $inquiry->buyer_id, $data['style_id']);
        }
        $this->checkMerchandiser($company, $data['merchandiser_id'] ?? null);

        return $this->merchandise->transaction($company, function () use ($company, $inquiry, $baseVersion, $data, $actor) {
            $inquiry = $this->merchandise->locked($company, $inquiry, $baseVersion, ['open', 'quoted']);
            $old = $this->values($inquiry);
            $inquiry->fill(array_intersect_key($data, array_flip(['style_id', 'title', 'season', 'quantity', 'currency_code', 'target_price_minor', 'target_ship_on', 'merchandiser_id', 'note'])));
            $inquiry->version++;
            $inquiry->save();
            $this->audit->record('merchandising.inquiry_updated', $inquiry, old: $old, new: $this->values($inquiry), actor: $actor, organizationId: $company->getKey());

            return $inquiry;
        });
    }

    /** The buyer went elsewhere (lost, with the reason) or the inquiry is not needed (cancelled). */
    public function close(Organization $company, Inquiry $inquiry, int $baseVersion, string $status, ?string $reason, User $actor): Inquiry
    {
        return $this->merchandise->transaction($company, function () use ($company, $inquiry, $baseVersion, $status, $reason, $actor) {
            $inquiry = $this->merchandise->locked($company, $inquiry, $baseVersion, ['open', 'quoted']);
            $inquiry->forceFill(['status' => $status, 'lost_reason' => $status === 'lost' ? $reason : null, 'version' => $inquiry->version + 1])->save();
            $this->audit->record("merchandising.inquiry_{$status}", $inquiry, new: $this->values($inquiry), reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $inquiry;
        });
    }

    /** Moved on by its quotations (quoted when one is sent, won when one is accepted); inside the caller's transaction. */
    public function moveTo(Organization $company, string $inquiryId, string $status): void
    {
        $inquiry = $this->merchandise->query(Inquiry::class, $company)->whereKey($inquiryId)->lockForUpdate()->firstOrFail();
        $from = ['quoted' => ['open'], 'won' => ['open', 'quoted']][$status];
        if (in_array($inquiry->status, $from, true)) {
            $inquiry->forceFill(['status' => $status, 'version' => $inquiry->version + 1])->save();
        }
    }

    /** A style, when named, must be the buyer's own in the factory. */
    public function checkStyle(Organization $company, string $buyerId, ?string $styleId): void
    {
        if ($styleId === null) {
            return;
        }
        $style = $this->orders->style($company, $styleId) ?? throw MerchandisingException::notFound('style');
        if ($style['buyer_id'] !== $buyerId) {
            throw MerchandisingException::styleOfOtherBuyer();
        }
    }

    private function checkMerchandiser(Organization $company, ?string $userId): void
    {
        if ($userId !== null && ! $this->merchandise->isMember($company, $userId)) {
            throw ValidationException::withMessages(['merchandiser_id' => __('merchandising::merchandising.validation.member')]);
        }
    }

    /** @return array<string, mixed> */
    public function values(Inquiry $inquiry): array
    {
        return [
            ...$inquiry->only(['number', 'status', 'buyer_id', 'style_id', 'title', 'quantity', 'currency_code', 'target_price_minor', 'merchandiser_id', 'factory_order_id']),
            'target_ship_on' => $inquiry->target_ship_on?->toDateString(),
        ];
    }
}
