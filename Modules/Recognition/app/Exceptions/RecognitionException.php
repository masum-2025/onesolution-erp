<?php

namespace Modules\Recognition\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Recognition errors: a translated message (recognition::recognition.errors.*)
 * that says what to do next, and a stable code.
 */
class RecognitionException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'recognition::recognition.errors.'.$this->errorCode;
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
        return new self('no_currency', 409, [], ['field' => 'cash_minor']);
    }

    public static function typeCodeTaken(): self
    {
        return new self('type_code_taken', 422, [], ['field' => 'code']);
    }

    /** The person is not one this company can give an award to (wrong kind, module off, not found). */
    public static function recipientNotHere(): self
    {
        return new self('recipient_not_here', 422, [], ['field' => 'recipients']);
    }

    public static function notPending(): self
    {
        return new self('not_pending', 409);
    }

    /** Maker-checker: the one who gave a cash award cannot approve it. */
    public static function ownAward(): self
    {
        return new self('own_award', 403);
    }

    /** Only an approved award goes on the website. */
    public static function notApproved(): self
    {
        return new self('not_approved', 409);
    }

    /** The rule asks for the person's (or guardian's) consent first. */
    public static function needsConsent(): self
    {
        return new self('needs_consent', 422, [], ['field' => 'consent_note']);
    }

    /** A decided cash award is changed only by cancelling it and giving it again. */
    public static function decided(): self
    {
        return new self('decided', 409);
    }
}
