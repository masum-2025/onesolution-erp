<?php

namespace Modules\TradeSchemes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trade scheme was approved and is now given on dealer orders.
 * Manifest event "trade_schemes.scheme.activated". Ids only.
 */
class SchemeActivated
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $schemeId,
    ) {}

    public function name(): string
    {
        return 'trade_schemes.scheme.activated';
    }
}
