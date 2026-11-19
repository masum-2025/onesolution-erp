<?php

namespace Modules\Merchandising\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Merchandising errors: a translated message (merchandising::merchandising.errors.*)
 * that says what to do next, and a stable code.
 */
class MerchandisingException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'merchandising::merchandising.errors.'.$this->errorCode;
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

    public static function merchandiserOnly(): self
    {
        return new self('merchandiser_only', 403);
    }

    public static function unknownStep(): self
    {
        return new self('unknown_step', 404);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function notABuyer(): self
    {
        return new self('not_a_buyer', 422);
    }

    public static function styleOfOtherBuyer(): self
    {
        return new self('style_of_other_buyer', 422);
    }

    public static function openQuotation(string $number): self
    {
        return new self('open_quotation', 409, ['number' => $number]);
    }

    public static function quoteExpired(string $date): self
    {
        return new self('quote_expired', 422, ['date' => $date]);
    }

    public static function incotermNotAllowed(string $incoterm): self
    {
        return new self('incoterm_not_allowed', 422, ['incoterm' => $incoterm]);
    }

    public static function styleNeeded(): self
    {
        return new self('style_needed', 422);
    }

    public static function nothingChanged(): self
    {
        return new self('nothing_changed', 422);
    }

    public static function tnaExists(): self
    {
        return new self('tna_exists', 409);
    }

    public static function templateNeeded(): self
    {
        return new self('template_needed', 422);
    }

    public static function templateInactive(string $code): self
    {
        return new self('template_inactive', 422, ['code' => $code]);
    }

    public static function noShipDate(): self
    {
        return new self('no_ship_date', 422);
    }

    public static function noMaterials(): self
    {
        return new self('no_materials', 422);
    }

    public static function procurementOff(): self
    {
        return new self('procurement_off', 422);
    }
}
