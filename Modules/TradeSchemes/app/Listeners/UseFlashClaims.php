<?php

namespace Modules\TradeSchemes\Listeners;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Events\PrimaryOrderDelivered;
use Modules\TradeSchemes\Services\FlashOffers;

/** DL-5a-1: goods went out to a dealer: what a flash offer gave on them uses up the dealer's claims. */
class UseFlashClaims
{
    public function __construct(private FlashOffers $offers) {}

    public function handle(PrimaryOrderDelivered $event): void
    {
        $company = Organization::query()->find($event->companyId);
        if ($company !== null) {
            $this->offers->useFromDelivery($company, $event->deliveryId);
        }
    }
}
