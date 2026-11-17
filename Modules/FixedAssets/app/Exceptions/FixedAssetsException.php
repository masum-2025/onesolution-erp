<?php

namespace Modules\FixedAssets\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Fixed asset errors: a translated message (fixed_assets::assets.errors.*)
 * that says what to do next, and a stable code.
 */
class FixedAssetsException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'fixed_assets::assets.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what}_not_found", 404);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function noCurrency(): self
    {
        return new self('no_currency', 409);
    }

    /** Cheaper than the capitalisation threshold: an expense, not an asset. */
    public static function belowThreshold(string $amount): self
    {
        return new self('below_threshold', 422, ['amount' => $amount], ['field' => 'cost_minor']);
    }

    public static function tagTaken(): self
    {
        return new self('tag_taken', 422, [], ['field' => 'tag_no']);
    }

    public static function categoryCodeTaken(): self
    {
        return new self('category_code_taken', 422, [], ['field' => 'code']);
    }

    public static function disposed(): self
    {
        return new self('disposed', 409);
    }

    public static function alreadyAssigned(): self
    {
        return new self('already_assigned', 409);
    }

    public static function notAssigned(): self
    {
        return new self('not_assigned', 409);
    }

    /** The holder's module is off or the person is not in this company. */
    public static function holderNotHere(): self
    {
        return new self('holder_not_here', 422, [], ['field' => 'holder_id']);
    }

    public static function unitNotHere(): self
    {
        return new self('unit_not_here', 422, [], ['field' => 'to_unit_id']);
    }

    /** Depreciation or a disposal is in the books: the asset stays. */
    public static function inUse(): self
    {
        return new self('in_use', 409);
    }

    public static function futurePeriod(): self
    {
        return new self('future_period', 422, [], ['field' => 'period']);
    }

    /** A later month is already posted; months go in order. */
    public static function periodClosed(string $last): self
    {
        return new self('period_closed', 409, ['period' => $last], ['field' => 'period']);
    }

    public static function nothingToPost(): self
    {
        return new self('nothing_to_post', 422, [], ['field' => 'period']);
    }

    public static function disposalPending(): self
    {
        return new self('disposal_pending', 409);
    }

    public static function notPending(): self
    {
        return new self('not_pending', 409);
    }

    /** The person who asked for a disposal cannot approve it too. */
    public static function ownDisposal(): self
    {
        return new self('own_disposal', 403);
    }

    public static function badDocument(): self
    {
        return new self('bad_document', 422, [], ['field' => 'document']);
    }
}
