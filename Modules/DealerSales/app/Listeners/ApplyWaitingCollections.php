<?php

namespace Modules\DealerSales\Listeners;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Accounting\Events\JournalPosted;
use Modules\DealerSales\Services\Collections;

/**
 * DL-3a-1: the books posted something (an invoice may now be owed): money a
 * dealer paid that waits on account is applied to it. Only a document's
 * posting matters (sales documents are the only ones that open dues);
 * nothing when Dealer sales is off for the company.
 */
class ApplyWaitingCollections implements ShouldQueue
{
    public function __construct(private Collections $collections, private ModuleResolver $modules) {}

    public function handle(JournalPosted $event): void
    {
        if ($event->sourceModule !== 'accounting' || $event->sourceType !== 'document') {
            return;
        }
        $company = Organization::query()->find($event->organizationId);
        if ($company === null || ! $this->modules->isEnabled('dealer_sales', $company)) {
            return;
        }
        $this->collections->applyWaiting($company);
    }
}
