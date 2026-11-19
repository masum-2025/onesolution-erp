<?php

namespace Modules\ProductDev\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Product development errors: a translated message (product_dev::product_dev.errors.*)
 * that says what to do next, and a stable code.
 */
class ProductDevException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'product_dev::product_dev.errors.'.$this->errorCode;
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

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function openDraft(int $versionNo): self
    {
        return new self('open_tech_pack', 409, ['version' => $versionNo]);
    }

    public static function openCostSheet(string $number, int $revision): self
    {
        return new self('open_cost_sheet', 409, ['number' => $number, 'revision' => $revision]);
    }

    public static function inactive(string $code): self
    {
        return new self('inactive', 422, ['code' => $code]);
    }

    public static function techPackOfOtherStyle(): self
    {
        return new self('tech_pack_of_other_style', 422);
    }

    public static function notSameCurrency(): self
    {
        return new self('not_same_currency', 422);
    }

    public static function noApprovedSheet(): self
    {
        return new self('no_approved_sheet', 404);
    }

    public static function emptySheet(): self
    {
        return new self('empty_sheet', 422);
    }
}
