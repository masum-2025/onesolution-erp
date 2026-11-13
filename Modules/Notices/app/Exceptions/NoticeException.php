<?php

namespace Modules\Notices\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Notice errors: a translated message (notices::notices.errors.*) that says
 * what to do next, and a stable code.
 */
class NoticeException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'notices::notices.errors.'.$this->errorCode;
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

    /** Sent or cancelled: it can no longer change. */
    public static function notChangeable(string $status): self
    {
        return new self('not_changeable', 409, extra: ['status' => $status]);
    }

    public static function invalid(string $code, string $field, array $replace = []): self
    {
        return new self($code, 422, $replace, ['field' => $field]);
    }

    /** The sender may not reach this audience (a teacher: only their own sections). */
    public static function audienceNotAllowed(): self
    {
        return new self('audience_not_allowed', 403);
    }

    /** SMS is not turned on for the partner: where to turn it on. */
    public static function smsOff(): self
    {
        return new self('sms_off', 422, extra: ['field' => 'channels']);
    }

    public static function dailyLimit(int $limit, int $used, int $wanted): self
    {
        return new self('sms_daily_limit', 422, ['limit' => $limit, 'left' => max(0, $limit - $used)], ['limit' => $limit, 'used' => $used, 'wanted' => $wanted]);
    }

    public static function nobody(): self
    {
        return new self('no_recipients', 422, extra: ['field' => 'audience']);
    }
}
