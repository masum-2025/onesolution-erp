<?php

namespace Modules\TradeSchemes\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Trade schemes errors: a translated message
 * (trade_schemes::trade_schemes.errors.*) that says what to do next, and a
 * stable code.
 */
class TradeSchemesException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'trade_schemes::trade_schemes.errors.'.$this->errorCode;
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

    public static function noSlabs(): self
    {
        return new self('no_slabs', 422);
    }

    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    public static function budgetClosed(): self
    {
        return new self('budget_closed', 422);
    }

    /** A scheme's dates must lie inside its budget's period. */
    public static function outsideBudget(string $from, string $to): self
    {
        return new self('outside_budget', 422, ['from' => $from, 'to' => $to]);
    }

    /** The budget cannot go below what its schemes have already cost. */
    public static function belowAccrued(string $accrued): self
    {
        return new self('below_accrued', 422, ['accrued' => $accrued]);
    }

    /** DL-4a-2: a target sent for approval needs at least one dealer line. */
    public static function noTargetLines(): self
    {
        return new self('no_target_lines', 422);
    }

    /** Commission on this basis is switched off by rule. */
    public static function basisOff(string $basis): self
    {
        return new self("basis_off_{$basis}", 422);
    }

    /** A commission run only for a period that has ended. */
    public static function periodOpen(string $until): self
    {
        return new self('period_open', 422, ['until' => $until]);
    }

    /** The plan already has a run for this period that is not sent back. */
    public static function runExists(string $number): self
    {
        return new self('run_exists', 409, ['number' => $number]);
    }

    /** No cash-back is owed on this scheme that is not already claimed. */
    public static function nothingToClaim(): self
    {
        return new self('nothing_to_claim', 422);
    }

    /** The dealer has no customer record to put a credit note on. */
    public static function dealerNoContact(): self
    {
        return new self('dealer_no_contact', 422);
    }

    /** The claim is settled by someone other than the one who approved it. */
    public static function ownSettlement(): self
    {
        return new self('own_settlement', 403);
    }

    /** DL-5a-1: rule trade_schemes.flash_offers is off where the offer is made or claimed. */
    public static function flashOff(): self
    {
        return new self('flash_off', 422);
    }

    /** A flash offer whose end has passed is not put live. */
    public static function flashOver(): self
    {
        return new self('flash_over', 422);
    }

    /** Claims only while the offer is live (approved, between its times). */
    public static function flashNotOpen(): self
    {
        return new self('flash_not_open', 409);
    }

    /** More than the offer has left. */
    public static function flashSoldOut(string $left): self
    {
        return new self('flash_sold_out', 409, ['left' => $left]);
    }

    /** More than one dealer may take of the offer. */
    public static function flashDealerCap(string $left): self
    {
        return new self('flash_dealer_cap', 409, ['left' => $left]);
    }

    /** The offer is not for this dealer. */
    public static function flashNotForDealer(): self
    {
        return new self('flash_not_for_dealer', 403);
    }
}
