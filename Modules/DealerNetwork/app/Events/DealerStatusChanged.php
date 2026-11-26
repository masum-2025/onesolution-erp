<?php

namespace Modules\DealerNetwork\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer moved from one status to another (sent, approved, sent back,
 * suspended, reactivated, closed): orders and credit react to it.
 * Manifest event "dealer_network.dealer.status_changed". Ids only.
 */
class DealerStatusChanged
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $from,
        public string $to,
    ) {}

    public function name(): string
    {
        return 'dealer_network.dealer.status_changed';
    }
}
