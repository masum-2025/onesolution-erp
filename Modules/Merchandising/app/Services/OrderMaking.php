<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;

/**
 * An accepted quotation becomes the buyer's order in the factory, once per
 * inquiry: the buyer's style, the agreed price and currency, the ship date
 * and pieces per variant (FactoryErp checks them). A TNA plan follows from
 * the template given or the unit's default, when there is one.
 */
class OrderMaking
{
    public function __construct(
        private Merchandise $merchandise,
        private Inquiries $inquiries,
        private BuyerOrders $orders,
        private TnaPlans $plans,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated by ConvertRequest.
     * @return array<string, mixed> The order (BuyerOrders::summary()).
     */
    public function convert(Organization $company, Quotation $quotation, array $data, User $actor): array
    {
        $inquiry = $this->merchandise->query(Inquiry::class, $company)->whereKey($quotation->inquiry_id)->firstOrFail();
        if ($inquiry->factory_order_id !== null) {
            return $this->orders->summary($company, $inquiry->factory_order_id) ?? throw MerchandisingException::notFound('order');
        }
        if ($quotation->status !== 'accepted') {
            throw MerchandisingException::wrongStatus($quotation->status);
        }
        $styleId = $data['style_id'] ?? $inquiry->style_id ?? throw MerchandisingException::styleNeeded();
        $this->inquiries->checkStyle($company, $inquiry->buyer_id, $styleId);
        $shipOn = $data['ship_on'] ?? $inquiry->target_ship_on?->toDateString() ?? throw MerchandisingException::noShipDate();

        return $this->merchandise->transaction($company, function () use ($company, $quotation, $inquiry, $styleId, $shipOn, $data, $actor) {
            $inquiry = $this->merchandise->locked($company, $inquiry, null, ['won']);
            if ($inquiry->factory_order_id !== null) {
                return $this->orders->summary($company, $inquiry->factory_order_id);
            }
            $order = $this->orders->create($company, $this->merchandise->unit($inquiry->unit_id), [
                'style_id' => $styleId, 'ship_on' => $shipOn, 'currency' => $quotation->currency_code, 'unit_price_minor' => $quotation->unit_price_minor,
                'po_number' => $data['po_number'] ?? null, 'note' => $data['note'] ?? null, 'lines' => $data['lines'], 'op_id' => $data['op_id'] ?? null,
            ], $actor);
            $inquiry->forceFill(['factory_order_id' => $order['id'], 'style_id' => $styleId, 'version' => $inquiry->version + 1])->save();
            $this->audit->record('merchandising.order_made', $inquiry, new: [
                'quotation' => "{$quotation->number}/{$quotation->revision}", 'order_id' => $order['id'], 'order_number' => $order['number'], 'pieces' => $order['pieces'],
            ], actor: $actor, organizationId: $company->getKey());

            $templateId = $data['tna_template_id'] ?? null;
            $default = $this->merchandise->rule('default_tna_template', $this->merchandise->unit($inquiry->unit_id));
            if ($templateId !== null || (is_string($default) && $default !== '')) {
                $this->plans->create($company, $order, $templateId, $actor);
            }

            return $order;
        });
    }
}
