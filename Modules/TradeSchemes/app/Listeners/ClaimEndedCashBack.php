<?php

namespace Modules\TradeSchemes\Listeners;

use App\Platform\Tenancy\Models\Organization;
use Modules\TradeSchemes\Events\SchemeEnded;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Services\Claims;
use Modules\TradeSchemes\Services\SchemeBooks;

/** DL-4a-2: a cash-back scheme ended: each dealer's cash-back becomes a claim waiting for approval. */
class ClaimEndedCashBack
{
    public function __construct(private Claims $claims, private SchemeBooks $books) {}

    public function handle(SchemeEnded $event): void
    {
        $company = Organization::query()->find($event->companyId);
        $scheme = $company === null ? null : $this->books->query(Scheme::class, $company)->whereKey($event->schemeId)->first();
        if ($scheme !== null && $scheme->kind === 'cash_back') {
            $this->claims->fromScheme($company, $scheme, null);
        }
    }
}
