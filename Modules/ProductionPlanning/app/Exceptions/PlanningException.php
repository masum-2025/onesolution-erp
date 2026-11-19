<?php

namespace Modules\ProductionPlanning\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Production planning errors: a translated message
 * (production_planning::production_planning.errors.*) that says what to do
 * next, and a stable code.
 */
class PlanningException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'production_planning::production_planning.errors.'.$this->errorCode;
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

    public static function orderNotOpen(string $number): self
    {
        return new self('order_not_open', 422, ['number' => $number]);
    }

    public static function overPlanned(int $open): self
    {
        return new self('over_planned', 422, ['open' => $open], ['open' => $open]);
    }

    public static function noMinutes(): self
    {
        return new self('no_minutes', 422);
    }

    public static function noCapacity(string $line): self
    {
        return new self('no_capacity', 422, ['line' => $line]);
    }

    public static function firmWouldMove(string $number): self
    {
        return new self('firm_would_move', 409, ['number' => $number], ['plan' => $number]);
    }

    public static function dayTaken(): self
    {
        return new self('day_taken', 422);
    }

    public static function procurementOff(): self
    {
        return new self('procurement_off', 409);
    }

    public static function nothingShort(): self
    {
        return new self('nothing_short', 422);
    }
}
