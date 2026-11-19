<?php

namespace Modules\Procurement\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Procurement errors: a translated message (procurement::procurement.errors.*)
 * that says what to do next, and a stable code.
 */
class ProcurementException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'procurement::procurement.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function noCurrency(): self
    {
        return new self('no_currency', 409);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what}_not_found", 404);
    }

    public static function wrongStatus(string $status): self
    {
        return new self('wrong_status', 409, ['status' => $status]);
    }

    public static function ownRecord(): self
    {
        return new self('own_record', 403);
    }

    public static function unknownStep(): self
    {
        return new self('unknown_step', 404);
    }

    public static function supplierNotApproved(string $name): self
    {
        return new self('supplier_not_approved', 422, ['name' => $name]);
    }

    public static function supplierInactive(string $name): self
    {
        return new self('supplier_inactive', 422, ['name' => $name]);
    }

    public static function quotesNeeded(int $needed, int $have): self
    {
        $numbers = ['needed' => (string) $needed, 'have' => (string) $have];

        return new self('quotes_needed', 422, $numbers, $numbers);
    }

    public static function overReceipt(string $item, string $most): self
    {
        return new self('over_receipt', 422, ['item' => $item, 'most' => $most], ['most' => $most]);
    }

    public static function nothingReceived(): self
    {
        return new self('nothing_received', 422);
    }

    public static function notBillable(): self
    {
        return new self('not_billable', 409);
    }

    public static function billsUnavailable(): self
    {
        return new self('bills_unavailable', 409);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }
}
