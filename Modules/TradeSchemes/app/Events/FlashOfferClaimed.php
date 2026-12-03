<?php

namespace Modules\TradeSchemes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * DL-5a-1: a dealer claimed part of a flash offer (held for it until its
 * order). Manifest event "trade_schemes.flash_offer.claimed". Ids only.
 */
class FlashOfferClaimed
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $schemeId,
        public string $claimId,
        public string $dealerId,
    ) {}

    public function name(): string
    {
        return 'trade_schemes.flash_offer.claimed';
    }
}
