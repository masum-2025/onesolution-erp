<?php

namespace Modules\FieldForce\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Field force errors: a translated message (field_force::field_force.errors.*)
 * that says what to do next, and a stable code.
 */
class FieldForceException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'field_force::field_force.errors.'.$this->errorCode;
    }

    public static function visitsOff(): self
    {
        return new self('visits_off', 403);
    }

    public static function outletNotFound(): self
    {
        return new self('outlet_not_found', 404);
    }

    public static function visitNotFound(): self
    {
        return new self('visit_not_found', 404);
    }

    public static function notWorking(): self
    {
        return new self('not_working', 409);
    }

    public static function visitOpen(): self
    {
        return new self('visit_open', 409);
    }

    public static function visitFinished(): self
    {
        return new self('visit_finished', 409);
    }

    public static function visitOverlap(): self
    {
        return new self('visit_overlap', 409);
    }

    public static function locationNeeded(): self
    {
        return new self('location_needed', 409);
    }

    public static function locationVague(int $accuracy, int $max): self
    {
        return new self('location_vague', 422, ['accuracy' => (string) $accuracy, 'max' => (string) $max]);
    }

    public static function tooFar(int $metres, string $name): self
    {
        return new self('too_far', 403, ['metres' => (string) $metres, 'name' => $name]);
    }

    public static function offlineTooOld(int $hours): self
    {
        return new self('offline_too_old', 422, ['hours' => (string) $hours]);
    }

    public static function offlineFuture(): self
    {
        return new self('offline_future', 422);
    }
}
