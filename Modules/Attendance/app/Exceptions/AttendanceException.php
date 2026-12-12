<?php

namespace Modules\Attendance\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Attendance errors: a translated message (attendance::attendance.errors.*)
 * that says what to do next, and a stable code.
 */
class AttendanceException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'attendance::attendance.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function employeeNotFound(): self
    {
        return new self('employee_not_found', 404);
    }

    public static function shiftNotFound(): self
    {
        return new self('shift_not_found', 404);
    }

    public static function holidayNotFound(): self
    {
        return new self('holiday_not_found', 404);
    }

    public static function punchNotFound(): self
    {
        return new self('punch_not_found', 404);
    }

    public static function correctionNotFound(): self
    {
        return new self('correction_not_found', 404);
    }

    public static function notLinked(): self
    {
        return new self('not_linked', 409);
    }

    public static function selfPunchOff(): self
    {
        return new self('self_punch_off', 403);
    }

    public static function locationNeeded(): self
    {
        return new self('location_needed', 409);
    }

    public static function notEmployed(): self
    {
        return new self('not_employed', 409);
    }

    public static function punchVoided(): self
    {
        return new self('punch_voided', 409);
    }

    public static function correctionDecided(): self
    {
        return new self('correction_decided', 409);
    }

    public static function ownCorrection(): self
    {
        return new self('own_correction', 403);
    }

    public static function unknownStep(): self
    {
        return new self('unknown_step', 404);
    }

    public static function rangeTooLong(int $days): self
    {
        return new self('range_too_long', 422, ['days' => (string) $days]);
    }

    /**
     * @param  array<string, mixed>  $current
     */
    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function locationNotFound(): self
    {
        return new self('location_not_found', 404);
    }

    public static function noWorkplaces(): self
    {
        return new self('no_workplaces', 409);
    }

    public static function locationVague(int $accuracy, int $max): self
    {
        return new self('location_vague', 422, ['accuracy' => (string) $accuracy, 'max' => (string) $max]);
    }

    public static function outsideWorkplace(int $metres, string $name): self
    {
        return new self('outside_workplace', 403, ['metres' => (string) $metres, 'name' => $name]);
    }

    /** A check-out before it opens, not said to be leaving early. */
    public static function checkoutNotOpen(string $time): self
    {
        return new self('checkout_not_open', 422, ['time' => $time]);
    }

    /** The screen asked for another step than the one due now (an old page). */
    public static function tapOutOfStep(): self
    {
        return new self('tap_out_of_step', 409);
    }

    public static function offlineTooOld(int $hours): self
    {
        return new self('offline_too_old', 422, ['hours' => (string) $hours]);
    }

    public static function timerNotFound(): self
    {
        return new self('timer_not_found', 404);
    }

    public static function timerOff(): self
    {
        return new self('timer_off', 409);
    }

    public static function useTimer(): self
    {
        return new self('use_timer', 409);
    }

    public static function timerRunning(): self
    {
        return new self('timer_running', 409);
    }

    public static function timerNotRunning(): self
    {
        return new self('timer_not_running', 409);
    }

    public static function timerStopped(): self
    {
        return new self('timer_stopped', 409);
    }

    public static function timerStillRunning(): self
    {
        return new self('timer_still_running', 409);
    }

    public static function timerRejected(): self
    {
        return new self('timer_rejected', 409);
    }

    public static function timerOverlap(): self
    {
        return new self('timer_overlap', 409);
    }

    public static function alreadyOnBreak(): self
    {
        return new self('already_on_break', 409);
    }

    public static function notOnBreak(): self
    {
        return new self('not_on_break', 409);
    }

    public static function ownTimer(): self
    {
        return new self('own_timer', 403);
    }

    public static function timerDay(): self
    {
        return new self('timer_day', 409);
    }

    public static function offlineFuture(): self
    {
        return new self('offline_future', 422);
    }
}
