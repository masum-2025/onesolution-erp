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

    /** The blueprint (or the code it makes) has problems: nothing was written. */
    public static function hasProblems(array $problems): self
    {
        return new self('has_problems', 422, [], ['problems' => $problems]);
    }
}
