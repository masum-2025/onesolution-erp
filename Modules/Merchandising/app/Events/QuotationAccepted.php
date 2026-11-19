<?php

namespace Modules\Merchandising\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The buyer accepted a quotation (the inquiry is won). Manifest event
 * "merchandising.quotation.accepted". Ids only.
 */
class QuotationAccepted
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $quotationId,
        public string $inquiryId,
    ) {}

    public function name(): string
    {
        return 'merchandising.quotation.accepted';
    }
}
