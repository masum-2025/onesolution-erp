<?php

namespace Modules\TradeSchemes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * DL-5a-1: a flash offer was approved and is live (or will be at its start).
 * Manifest event "trade_schemes.flash_offer.published". Ids only.
 */
class FlashOfferPublished
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $schemeId,
    ) {}

    public function name(): string
    {
        return 'trade_schemes.flash_offer.published';
    }
}
