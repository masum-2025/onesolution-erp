<?php

namespace Modules\Library\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Library errors: a translated message (library::library.errors.*) that says
 * what to do next, and a stable code.
 */
class LibraryException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'library::library.errors.'.$this->errorCode;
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

    public static function invalid(string $code, string $field, array $replace = []): self
    {
        return new self($code, 422, $replace, ['field' => $field]);
    }

    /** The copy is out, lost, damaged or withdrawn: it cannot be lent now. */
    public static function copyNotAvailable(string $status): self
    {
        return new self('copy_not_available', 409, ['status' => __('library::library.copy_status.'.$status)], ['status' => $status]);
    }

    public static function notOnLoan(): self
    {
        return new self('not_on_loan', 409);
    }

    public static function memberInactive(): self
    {
        return new self('member_inactive', 422, extra: ['field' => 'member']);
    }

    public static function limitReached(int $limit): self
    {
        return new self('limit_reached', 422, ['limit' => $limit], ['field' => 'member', 'limit' => $limit]);
    }

    public static function hasOverdue(int $count): self
    {
        return new self('has_overdue', 422, ['count' => $count], ['field' => 'member', 'count' => $count]);
    }

    public static function renewalsUsed(int $max): self
    {
        return new self('renewals_used', 422, ['max' => $max], ['max' => $max]);
    }

    public static function overdueRenewal(): self
    {
        return new self('overdue_renewal', 422);
    }

    /** Fines, billed, paid or waived, are settled once. */
    public static function fineSettled(string $status): self
    {
        return new self('fine_settled', 409, extra: ['status' => $status]);
    }

    public static function inUse(string $what): self
    {
        return new self("{$what}_in_use", 409);
    }

    public static function moduleOff(string $module): self
    {
        return new self("{$module}_off", 422);
    }

    public static function alreadyMember(): self
    {
        return new self('already_member', 409);
    }

    public static function badFile(): self
    {
        return new self('bad_file', 422, extra: ['field' => 'file']);
    }

    public static function notBillable(): self
    {
        return new self('not_billable', 422);
    }
}
