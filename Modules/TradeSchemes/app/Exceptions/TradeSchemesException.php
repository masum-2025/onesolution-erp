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
}
