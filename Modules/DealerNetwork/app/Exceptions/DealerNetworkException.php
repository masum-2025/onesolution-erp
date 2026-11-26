<?php

namespace Modules\DealerNetwork\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Dealer network errors: a translated message
 * (dealer_network::dealer_network.errors.*) that says what to do next, and
 * a stable code.
 */
class DealerNetworkException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'dealer_network::dealer_network.errors.'.$this->errorCode;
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

    public static function inactive(string $code): self
    {
        return new self('inactive', 422, ['code' => $code]);
    }

    public static function noLevels(): self
    {
        return new self('no_levels', 422);
    }

    public static function wrongLevel(): self
    {
        return new self('wrong_level', 422);
    }

    public static function loop(): self
    {
        return new self('territory_loop', 422);
    }

    public static function levelInUse(): self
    {
        return new self('level_in_use', 409);
    }

    public static function outsideTerritories(): self
    {
        return new self('outside_territories', 403);
    }

    public static function parentDealerNeeded(): self
    {
        return new self('parent_dealer_needed', 422);
    }

    public static function parentDealerNotPrimary(): self
    {
        return new self('parent_dealer_not_primary', 422);
    }

    public static function ownApproval(): self
    {
        return new self('own_approval', 403);
    }

    public static function kycMissing(): self
    {
        return new self('kyc_missing', 422);
    }

    public static function crmOff(): self
    {
        return new self('crm_off', 409);
    }
}
