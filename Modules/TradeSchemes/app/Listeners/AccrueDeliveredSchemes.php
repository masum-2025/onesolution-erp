<?php

namespace Modules\TradeSchemes\Listeners;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Events\PrimaryOrderDelivered;
use Modules\TradeSchemes\Services\Accruals;

/** Goods went out to a dealer: what the schemes on them cost goes to the schemes' budgets. */
class AccrueDeliveredSchemes
{
    public function __construct(private Accruals $accruals) {}

    public function handle(PrimaryOrderDelivered $event): void
    {
        $company = Organization::query()->find($event->companyId);
        if ($company !== null) {
            $this->accruals->fromDelivery($company, $event->deliveryId);
        }
    }
}
