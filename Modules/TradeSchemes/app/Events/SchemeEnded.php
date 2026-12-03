<?php

namespace Modules\TradeSchemes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trade scheme was ended (by hand); it gives nothing on new orders.
 * Manifest event "trade_schemes.scheme.ended". Ids only.
 */
class SchemeEnded
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $schemeId,
    ) {}

    public function name(): string
    {
        return 'trade_schemes.scheme.ended';
    }
}
