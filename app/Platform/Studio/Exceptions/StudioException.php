<?php

namespace App\Platform\Studio\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

class StudioException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'studio.errors.'.$this->errorCode;
    }

    /** The Studio belongs to the platform (the house partner) only. */
    public static function notHouse(): self
    {
        return new self('not_house', 403);
    }

    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    public static function keyTaken(): self
    {
        return new self('key_taken', 422, [], ['field' => 'key']);
    }

    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile', 409);
    }

    public static function unknownModule(): self
    {
        return new self('unknown_module', 422, [], ['field' => 'from_module']);
    }

    /** VB-6a: no usable template by that id. */
    public static function unknownTemplate(): self
    {
        return new self('unknown_template', 422, [], ['field' => 'from_template']);
    }

    /** Code is made on a developer machine only. */
    public static function generateOff(): self
    {
        return new self('generate_off', 403);
    }

    /** VB-4: the AI cannot read now (no key, slow, refused, month's limit): no draft was made. */
    public static function aiUnavailable(): self
    {
        return new self('ai_unavailable', 503);
    }

    /** VB-4: the AI answered something that is not a blueprint: no draft was made. */
    public static function aiBadDraft(): self
    {
        return new self('ai_bad_draft', 422);
    }

    /** VB-5a: a version of this app already waits for a decision. */
    public static function alreadyPending(): self
    {
        return new self('already_pending', 409);
    }

    /** VB-5a: the one who sent a version cannot approve it (maker-checker). */
    public static function ownPublication(): self
    {
        return new self('own_publication', 403);
    }

    public static function publicationNotFound(): self
    {
        return new self('publication_not_found', 404);
    }

    /** VB-5a: someone decided (or retired) it meanwhile. */
    public static function publicationDecided(): self
    {
        return new self('publication_decided', 409);
    }

    /** The blueprint (or the code it makes) has problems: nothing was written. */
    public static function hasProblems(array $problems): self
    {
        return new self('has_problems', 422, [], ['problems' => $problems]);
    }
}
