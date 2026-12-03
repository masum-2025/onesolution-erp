<?php

namespace Modules\TradeSchemes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * DL-4a-2: a claim owed to a dealer (cash-back or commission) was approved.
 * Manifest event "trade_schemes.claim.approved". Ids and the amount only.
 */
class SchemeClaimApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $claimId,
        public int $amountMinor,
    ) {}

    public function name(): string
    {
        return 'trade_schemes.claim.approved';
    }
}
