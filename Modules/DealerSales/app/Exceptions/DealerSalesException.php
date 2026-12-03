<?php

namespace Modules\DealerSales\Exceptions;

use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Dealer sales errors: a translated message
 * (dealer_sales::dealer_sales.errors.*) that says what to do next, and a
 * stable code.
 */
class DealerSalesException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'dealer_sales::dealer_sales.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what}_not_found", 404);
    }

    public static function wrongStatus(string $status): self
    {
        return new self('wrong_status', 409, ['status' => $status]);
    }

    public static function unknownStep(): self
    {
        return new self('unknown_step', 404);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function ownApproval(): self
    {
        return new self('own_approval', 403);
    }

    public static function notYours(): self
    {
        return new self('not_yours', 403);
    }

    public static function noLines(): self
    {
        return new self('no_lines', 422);
    }

    public static function dealerNotActive(): self
    {
        return new self('dealer_not_active', 422);
    }

    public static function noChange(): self
    {
        return new self('no_change', 422);
    }

    public static function alreadyPending(): self
    {
        return new self('already_pending', 409);
    }

    public static function alreadyOnHold(): self
    {
        return new self('already_on_hold', 409);
    }

    public static function notOnHold(): self
    {
        return new self('not_on_hold', 409);
    }

    public static function depositShort(int $balance): self
    {
        return new self('deposit_short', 422, extra: ['balance_minor' => $balance]);
    }

    public static function alreadyReversed(): self
    {
        return new self('already_reversed', 409);
    }

    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    /** @param  list<string>  $itemIds */
    public static function notPriced(array $itemIds): self
    {
        return new self('not_priced', 422, extra: ['item_ids' => $itemIds]);
    }

    /** On hold, or over the credit left when the rule says block: what to pay first. */
    public static function creditBlocked(string $because, int $shortMinor, string $currency, ?string $holdReason): self
    {
        return new self("credit_{$because}", 422, ['short' => MoneyText::shown($shortMinor, $currency, app()->getLocale()), 'currency' => $currency, 'reason' => (string) $holdReason],
            extra: ['because' => $because, 'short_minor' => $shortMinor, 'currency' => $currency]);
    }

    public static function dealerCannotOrder(string $status): self
    {
        return new self('dealer_cannot_order', 422, ['status' => $status], extra: ['dealer_status' => $status]);
    }

    public static function warehouseNotFound(): self
    {
        return new self('warehouse_not_found', 422);
    }

    public static function overDelivery(string $itemId, int $remainingMilli): self
    {
        return new self('over_delivery', 422, extra: ['item_id' => $itemId, 'remaining_milli' => $remainingMilli]);
    }

    public static function partialNotAllowed(): self
    {
        return new self('partial_not_allowed', 422);
    }

    public static function nothingToDeliver(): self
    {
        return new self('nothing_to_deliver', 422);
    }

    public static function returnWindowClosed(int $days): self
    {
        return new self('return_window_closed', 422, ['days' => $days], extra: ['days' => $days]);
    }

    public static function overReturn(string $itemId, int $leftMilli): self
    {
        return new self('over_return', 422, extra: ['item_id' => $itemId, 'left_milli' => $leftMilli]);
    }

    /** DL-3a-1: this way of paying is switched off here (rule dealer_sales.collection_methods). */
    public static function methodOff(string $method): self
    {
        return new self('method_off', 422, ['method' => $method], extra: ['method' => $method]);
    }

    /** DL-3a-1: the person who collected a cheque never clears it. */
    public static function ownCollection(): self
    {
        return new self('own_collection', 403);
    }

    /** DL-3a-1: a receipt of this cheque still waits for approval in Accounting: reject it there, then mark the bounce. */
    public static function receiptWaiting(): self
    {
        return new self('receipt_waiting', 409);
    }
}
