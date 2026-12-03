<?php

namespace Modules\TradeSchemes\Listeners;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Events\DealerGoodsReturned;
use Modules\TradeSchemes\Services\Accruals;

/** DL-4a-2: goods came back from a dealer: what the schemes gave on them is taken off their budgets. */
class ReverseReturnedSchemes
{
    public function __construct(private Accruals $accruals) {}

    public function handle(DealerGoodsReturned $event): void
    {
        $company = Organization::query()->find($event->companyId);
        if ($company !== null) {
            $this->accruals->fromReturn($company, $event->returnId);
        }
    }
}
